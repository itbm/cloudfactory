package actions

import (
	"bufio"
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/migrate"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The export and the import of one database (docs/databases.md).
//
// The export sends a dump to the panel while the dump command operates, in pieces, as an
// account export does (export.go). The server keeps no copy. The dump is the dump of a backup
// (dumpCommand): no owners, no privileges and no DEFINER clauses, so that a database user can
// load it. The agent compresses it with gzip.
//
// A PostgreSQL export is plain SQL, not the custom format of a backup:
//
//   - A person can read it, and psql or a different tool can load it on a different server.
//   - The file has the same form as a MariaDB export: SQL with gzip.
//   - The custom format is compressed already, so gzip makes it no smaller.
//
// The import downloads the dump file from the panel first, to the directory of the worker.
// Then it loads the file as the temporary user of a restore, which can use only the one
// database. The database container runs the client:
//
//   - MariaDB: "mariadb --sandbox", which refuses the client commands. The import removes the
//     statements that select or make a database (importDump) and the DEFINER clauses.
//   - PostgreSQL, plain SQL: psql in restricted mode ("\restrict" with a random key), which
//     refuses all meta-commands of the dump, for example "\!" and "\connect". The import removes
//     the statements that set owners and privileges, as pg_restore --no-owner --no-privileges
//     does (pgPlainDump). The load is one transaction, so a failed load changes nothing.
//   - PostgreSQL, custom format of pg_dump: pg_restore, in one transaction.

// DumpUploader sends the file of a database export to the panel. It reads r to the end, and
// gives the number of bytes and their SHA-256 hash.
type DumpUploader interface {
	UploadDatabaseDump(ctx context.Context, dumpID string, r io.Reader) (size int64, sum string, err error)
}

// dumpIdle is the longest time with no data while the download of a dump file operates.
const dumpIdle = importIdle

// DumpsDir holds the dump file of each import while the job operates. The worker owns it.
func (d *Deps) DumpsDir() string { return filepath.Join(d.DataDir, "database-dumps") }

func (d *Deps) dumpFile(id string) string { return filepath.Join(d.DumpsDir(), id, "dump") }

// checkSiteUser refuses a Unix user that is not the Unix user of the website, when this server
// has the website (adversarial review, finding X2-01).
func (d *Deps) checkSiteUser(websiteID, unixUser string) error {
	site, err := d.State.Get(websiteID)
	if err != nil {
		return err
	}
	if site != nil && site.UnixUser != unixUser {
		return fmt.Errorf("the website %s does not have the Unix user %s", websiteID, unixUser)
	}
	return nil
}

// ExportDatabase sends a dump of one database to the panel. The result has "sizeBytes" and
// "sha256" of the file with gzip.
func (d *Deps) ExportDatabase(req *agentv1.ExportDatabaseRequest) (jobs.Job, error) {
	id, websiteID, unixUser, name := req.GetDumpId(), req.GetWebsiteId(), req.GetUnixUser(), req.GetName()
	if err := errors.Join(validate.ID(req.GetJobId()), validate.ID(id), validate.ID(websiteID), validate.UnixUser(unixUser), validate.TenantDatabaseName(unixUser, name)); err != nil {
		return jobs.Job{}, err
	}
	if err := sqlEngine(req.GetEngine()); err != nil {
		return jobs.Job{}, err
	}
	if _, err := serverKey(req.GetDatabaseServer()); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkSiteUser(websiteID, unixUser); err != nil {
		return jobs.Job{}, err
	}
	if d.Dumps == nil {
		return jobs.Job{}, errors.New("this agent cannot send a database export")
	}
	var size int64
	var sum string
	// The key of the website: an export, a backup and a restore of one website do not run at
	// the same time.
	return jobs.Job{ID: req.GetJobId(), Key: websiteID, Long: true, Steps: []jobs.Step{
		{Name: "Send the dump", Do: func(ctx context.Context) (err error) {
			size, sum, err = d.exportDatabase(ctx, req)
			return err
		}},
	}, Result: func() map[string]any {
		return map[string]any{"sizeBytes": size, "sha256": sum}
	}}, nil
}

// exportDatabase runs the dump command and sends its output with gzip to the panel.
func (d *Deps) exportDatabase(ctx context.Context, req *agentv1.ExportDatabaseRequest) (int64, string, error) {
	srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), req.GetDatabaseServer(), req.GetEngine())
	if err != nil {
		return 0, "", err
	}
	argv, err := d.exportDumpCommand(ctx, srv, req.GetName())
	if err != nil {
		return 0, "", err
	}
	var filter func(io.Reader) io.Reader
	if drv, err := sqlOf(srv.Engine); err == nil {
		filter = drv.dumpFilter()
	}
	release, err := d.backupSlot(ctx)
	if err != nil {
		return 0, "", err
	}
	defer release()
	upload := func(ctx context.Context, r io.Reader) (int64, string, error) {
		return d.Dumps.UploadDatabaseDump(ctx, req.GetDumpId(), r)
	}
	return d.sendStream(ctx, upload, func(ctx context.Context, w io.Writer) error {
		var stdin io.Reader
		if isManaged(srv.Engine) {
			// The first line names the database (writeDump).
			stdin = strings.NewReader(manageInput(req.GetName()))
		}
		pr, pw := io.Pipe()
		go func() { pw.CloseWithError(d.Run.Stream(ctx, stdin, pw, argv[0], argv[1:]...)) }()
		var dump io.Reader = pr
		if filter != nil {
			dump = filter(pr)
		}
		gz := gzip.NewWriter(w)
		_, err := io.Copy(gz, dump)
		// The dump command stops when the copy stops early.
		pr.CloseWithError(errExportStopped)
		if err != nil {
			return err
		}
		return gz.Close()
	})
}

// exportDumpCommand gives the dump command of a database export: the command of a backup
// (dumpCommand), but a PostgreSQL dump is plain SQL.
func (d *Deps) exportDumpCommand(ctx context.Context, s dbServer, name string) ([]string, error) {
	if s.Engine != "postgresql" {
		return d.dumpCommand(ctx, s, name)
	}
	if err := d.EnsureDatabaseService(ctx, s); err != nil {
		return nil, err
	}
	args, err := d.dbExec(s)
	if err != nil {
		return nil, err
	}
	return append(args, pgDumpArgs(name, "plain", pgSuperuserExtensions)...), nil
}

// importDumpFile loads a dump file of the panel into a database (ImportDatabase).
func (d *Deps) importDumpFile(req *agentv1.ImportDatabaseRequest) (jobs.Job, error) {
	id, websiteID, unixUser, engine, name := req.GetDumpId(), req.GetWebsiteId(), req.GetUnixUser(), req.GetEngine(), req.GetName()
	if err := errors.Join(validate.ID(req.GetJobId()), validate.ID(id), validate.ID(websiteID), validate.UnixUser(unixUser), validate.TenantDatabaseName(unixUser, name)); err != nil {
		return jobs.Job{}, err
	}
	if req.GetImportId() != "" || req.GetPath() != "" {
		return jobs.Job{}, errors.New("an import of a dump file has no archive")
	}
	if engine != "mariadb" && engine != "postgresql" {
		return jobs.Job{}, fmt.Errorf("the import cannot load a dump into a %s database", engineLabel(engine))
	}
	if err := checkCreateExtensions(engine, req.GetExtensions()); err != nil {
		return jobs.Job{}, err
	}
	if req.GetSizeBytes() <= 0 {
		return jobs.Job{}, errors.New("the job has no size for the dump file")
	}
	if _, err := serverKey(req.GetDatabaseServer()); err != nil {
		return jobs.Job{}, err
	}
	if err := d.checkSiteUser(websiteID, unixUser); err != nil {
		return jobs.Job{}, err
	}
	remove := func(context.Context) { os.RemoveAll(filepath.Dir(d.dumpFile(id))) }
	return jobs.Job{ID: req.GetJobId(), Key: websiteID, Long: true, Steps: []jobs.Step{
		{Name: "Get the dump", Do: func(ctx context.Context) error {
			return d.fetchDump(ctx, id, req.GetSizeBytes())
		}},
		{Name: "Load dump", Do: func(ctx context.Context) error {
			defer remove(ctx)
			return d.loadDumpFile(ctx, req)
		}},
	}, OnFailure: remove}, nil
}

// fetchDump downloads the dump file of an import from the panel. The file must have the size
// that the panel gave.
func (d *Deps) fetchDump(ctx context.Context, id string, size int64) error {
	if d.PanelDownload == nil {
		return errors.New("the agent cannot download from the panel")
	}
	dir := filepath.Dir(d.dumpFile(id))
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	f, err := os.OpenFile(d.dumpFile(id), os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	ctx, cancel := context.WithCancelCause(ctx)
	defer cancel(nil)
	w := &archiveWriter{what: "dump", w: f, max: size, dir: dir, idle: time.AfterFunc(dumpIdle, func() {
		cancel(errors.New("the download of the dump sent no data for 2 minutes"))
	})}
	defer w.idle.Stop()
	_, err = d.PanelDownload(ctx, "/api/agent/v1/database-dumps/"+id+"/file", w)
	if cause := context.Cause(ctx); err != nil && cause != nil && !errors.Is(cause, context.Canceled) {
		err = cause
	}
	if err != nil {
		return err
	}
	if w.n != size {
		return fmt.Errorf("the dump has %d bytes, not %d", w.n, size)
	}
	return f.Close()
}

// loadDumpFile loads the downloaded dump file into the database.
func (d *Deps) loadDumpFile(ctx context.Context, req *agentv1.ImportDatabaseRequest) error {
	f, err := os.Open(d.dumpFile(req.GetDumpId()))
	if err != nil {
		return fmt.Errorf("this server does not have the dump file: %w", err)
	}
	defer f.Close()
	plain, done, err := migrate.Decompress(f)
	if err != nil {
		return errors.New("the dump file is not plain SQL, and not SQL in gzip, bzip2 or zstd")
	}
	defer done()
	dump := bufio.NewReaderSize(plain, 64<<10)
	head, _ := dump.Peek(5)
	custom := bytes.Equal(head, []byte("PGDMP"))
	if custom && req.GetEngine() != "postgresql" {
		return errors.New("the dump file has the custom format of pg_dump; load it into a PostgreSQL database")
	}
	srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), req.GetDatabaseServer(), req.GetEngine())
	if err != nil {
		return err
	}
	drv, err := sqlOf(srv.Engine)
	if err != nil {
		return err
	}
	name := req.GetName()
	return d.loadDump(ctx, srv, name, req.GetExtensions(), !req.GetAdd(), func(ctx context.Context, restore, sql []string) error {
		switch {
		case srv.Engine == "mariadb":
			in := importDump(dump)
			if filter := drv.dumpFilter(); filter != nil {
				in = filter(in)
			}
			return d.Run.Stream(ctx, in, nil, restore[0], restore[1:]...)
		case custom:
			client := pgImportRestore(restore, req.GetAdd())
			return d.Run.Stream(ctx, dump, nil, client[0], client[1:]...)
		}
		client := append(sql, "--single-transaction", "--file=-")
		return d.Run.Stream(ctx, pgPlainDump(dump, pgRole(name, "readwrite"), randomHex(32)), nil, client[0], client[1:]...)
	})
}

// pgImportRestore gives the pg_restore command of an import: one transaction, so that a failed
// load changes nothing. With add, it removes no objects of the database.
func pgImportRestore(restore []string, add bool) []string {
	out := make([]string, 0, len(restore)+1)
	for _, a := range restore {
		if add && (a == "--clean" || a == "--if-exists") {
			continue
		}
		out = append(out, a)
	}
	return append(out, "--single-transaction")
}

// pgPlainDump prepares a plain PostgreSQL dump for psql. The first line puts psql in
// restricted mode with a random key: then psql refuses each meta-command of the dump, for
// example "\!", "\copy" and "\connect". Only "\unrestrict" with the key ends the mode, and the
// dump cannot know the key. Then the client uses the role of the database, as pg_restore
// --role does.
//
// A dump of pg_dump 18 has its own "\restrict" and "\unrestrict" lines, which psql refuses in
// restricted mode. The import removes them.
//
// A dump of pg_dump with no --no-owner and --no-privileges sets the owner and the privileges
// of each object for the roles of its server. The role of the database cannot use those
// roles, so the first such statement stops the load. The import removes these statements, as
// pg_restore --no-owner --no-privileges does: then the role of the database owns all objects
// (review of the database dumps, round 1).
//
// A line in the data of a COPY statement or in a string with dollar quotes, for example the
// body of a function, stays.
func pgPlainDump(dump io.Reader, role, key string) io.Reader {
	pr, pw := io.Pipe()
	go func() {
		if _, err := fmt.Fprintf(pw, "\\restrict %s\nSET ROLE \"%s\";\n", key, role); err != nil {
			return
		}
		br := bufio.NewReaderSize(dump, 64<<10)
		lineStart, copying, quote := true, false, ""
		for {
			part, err := br.ReadSlice('\n')
			if len(part) > 0 {
				// The last line of the dump can have no line end.
				whole := lineStart && (part[len(part)-1] == '\n' || errors.Is(err, io.EOF))
				line := bytes.TrimRight(part, "\r\n")
				switch {
				case copying:
					copying = !lineStart || !bytes.Equal(line, []byte(`\.`))
				case !lineStart || quote != "":
				case whole && pgCopyFromStdin(line):
					copying = true
				case whole && (pgRestrictLine(line) || pgOwnerLine(line)):
					part = nil
				}
				if !copying && len(part) > 0 {
					quote = pgDollarQuote(line, quote)
				}
				lineStart = len(part) == 0 || part[len(part)-1] == '\n'
				if _, werr := pw.Write(part); werr != nil {
					return
				}
			}
			if err != nil && !errors.Is(err, bufio.ErrBufferFull) {
				if errors.Is(err, io.EOF) {
					err = nil
				}
				pw.CloseWithError(err)
				return
			}
		}
	}()
	return pr
}

// pgCopyFromStdin reports whether a line of a dump starts the data of a COPY statement.
func pgCopyFromStdin(line []byte) bool {
	upper := bytes.ToUpper(line)
	return bytes.HasPrefix(upper, []byte("COPY ")) && bytes.HasSuffix(upper, []byte(" FROM STDIN;"))
}

// pgOwnerLine reports whether a line of a dump is a statement of pg_dump that sets an owner or
// privileges: the statements that pg_restore --no-owner --no-privileges leaves out. pg_dump
// writes each of them on one line, at the start of the line.
func pgOwnerLine(line []byte) bool {
	s := string(line)
	if !strings.HasSuffix(s, ";") {
		return false
	}
	for _, p := range []string{"GRANT ", "REVOKE ", "ALTER DEFAULT PRIVILEGES ", "SET SESSION AUTHORIZATION ", "RESET SESSION AUTHORIZATION;"} {
		if strings.HasPrefix(s, p) {
			return true
		}
	}
	return strings.HasPrefix(s, "ALTER ") && strings.Contains(s, " OWNER TO ")
}

// pgDollarQuote gives the tag of the string with dollar quotes (for example "$$" or "$_$")
// that is open at the end of a line of a dump. open is the tag at the start of the line, and
// "" is no string. The function knows strings in single quotes, quoted names and comments on
// one line only: pg_dump writes a string on many lines with dollar quotes or in the data of a
// COPY statement.
func pgDollarQuote(line []byte, open string) string {
	for i := 0; i < len(line); i++ {
		c := line[i]
		if open != "" {
			if c == '$' && bytes.HasPrefix(line[i:], []byte(open)) {
				i += len(open) - 1
				open = ""
			}
			continue
		}
		switch {
		case c == '\'' || c == '"':
			end := bytes.IndexByte(line[i+1:], c)
			if end < 0 {
				return ""
			}
			i += end + 1
		case c == '-' && i+1 < len(line) && line[i+1] == '-':
			return ""
		case c == '$' && (i == 0 || !pgNameByte(line[i-1])):
			// A tag is "$", a name or nothing, and "$". "$1" is a parameter. A "$" in a
			// name, for example "a$b$", starts no tag.
			j := i + 1
			for j < len(line) && line[j] != '$' && pgNameByte(line[j]) && (j > i+1 || !isDigit(line[j])) {
				j++
			}
			if j < len(line) && line[j] == '$' {
				open = string(line[i : j+1])
				i = j
			}
		}
	}
	return open
}

// pgNameByte reports whether c can be in a name of PostgreSQL that has no quotes.
func pgNameByte(c byte) bool {
	return c == '_' || c == '$' || c >= 0x80 || isDigit(c) || (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z')
}

func isDigit(c byte) bool { return c >= '0' && c <= '9' }

// pgRestrictLine reports whether a line of a dump is a "\restrict" or "\unrestrict" command.
func pgRestrictLine(line []byte) bool {
	s := strings.TrimLeft(string(line), " \t")
	return strings.HasPrefix(s, `\restrict`) || strings.HasPrefix(s, `\unrestrict`)
}
