package actions

import (
	"bytes"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"io"
	"os"
	"regexp"
	"slices"
	"strings"
	"sync"
	"testing"
	"testing/iotest"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
)

// dumpID is the ID of the dump in the panel in the tests.
const dumpID = "01JBQ3Z5K8N6T4W2X9Y7R5P3F1"

// fakeDumps is the panel of the database export tests. It keeps the file that the agent sends.
type fakeDumps struct {
	mu    sync.Mutex
	files map[string][]byte
	// fail makes the upload fail after the first bytes.
	fail error
}

func (f *fakeDumps) UploadDatabaseDump(_ context.Context, id string, r io.Reader) (int64, string, error) {
	if f.fail != nil {
		_, _ = io.ReadFull(r, make([]byte, 1))
		return 0, "", f.fail
	}
	data, err := io.ReadAll(r)
	if err != nil {
		return 0, "", err
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.files == nil {
		f.files = map[string][]byte{}
	}
	f.files[id] = data
	sum := sha256.Sum256(data)
	return int64(len(data)), hex.EncodeToString(sum[:]), nil
}

// dumpDeps gives the Deps of a dump test: the website of the tests, and a MariaDB and a
// PostgreSQL database server of its customer.
func dumpDeps(t *testing.T) (*Deps, *execx.Fake, *fakeDumps) {
	t.Helper()
	d, f, _ := deps(t)
	customerServers(t, d, "mariadb", "postgresql")
	if err := d.State.Put(&Site{ID: websiteID, UnixUser: "acme_x7k2", Port: 20000, Website: website(runtimeImage)}); err != nil {
		t.Fatal(err)
	}
	up := &fakeDumps{}
	d.Dumps = up
	return d, f, up
}

func exportDatabaseRequest(engine string) *agentv1.ExportDatabaseRequest {
	server := mariaServerID
	if engine == "postgresql" {
		server = pgServerID
	}
	return &agentv1.ExportDatabaseRequest{JobId: jobID, DumpId: dumpID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: engine, Name: "acme_x7k2_shop", DatabaseServer: server}
}

func stepNames(job jobs.Job) []string {
	var names []string
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	return names
}

func TestExportDatabaseSendsTheDumpWithGzip(t *testing.T) {
	d, f, up := dumpDeps(t)
	f.Rules = []execx.Rule{
		{Prefix: podmanOf(mariaServerKey) + "exec cf-mariadb-" + mariaServerKey + " mariadb-dump --user=root --single-transaction --routines --events acme_x7k2_shop",
			Output: "CREATE TABLE t (id int);\n/*!50013 DEFINER=`root`@`%` SQL SECURITY DEFINER */\nINSERT INTO t VALUES (1);\n"},
		{Prefix: podmanOf(pgServerKey) + "exec cf-postgresql-" + pgServerKey + " pg_dump --username=postgres --format=plain --no-owner --no-privileges --exclude-extension=postgis --exclude-extension=vector acme_x7k2_shop",
			Output: "CREATE TABLE public.t (id integer);\nCOPY public.t (id) FROM stdin;\n1\n\\.\n"},
	}
	job, err := d.ExportDatabase(exportDatabaseRequest("mariadb"))
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	if job.Key != websiteID || !job.Long || !slices.Equal(stepNames(job), []string{"Send the dump"}) {
		t.Errorf("key %q, long %v, steps %v: an export must not run at the same time as a backup of the website", job.Key, job.Long, stepNames(job))
	}
	// The MariaDB dump has no DEFINER clause, and it is compressed.
	if got := gunzip(t, up.files[dumpID]); strings.Contains(got, "DEFINER=") || !strings.Contains(got, "INSERT INTO t VALUES (1);") {
		t.Errorf("the MariaDB dump is %q", got)
	}
	sum := sha256.Sum256(up.files[dumpID])
	if r := job.Result(); r["sizeBytes"] != int64(len(up.files[dumpID])) || r["sha256"] != hex.EncodeToString(sum[:]) {
		t.Errorf("result %v", r)
	}

	// The PostgreSQL dump is plain SQL with gzip, with no extension that only a superuser makes.
	job, err = d.ExportDatabase(exportDatabaseRequest("postgresql"))
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	if got := gunzip(t, up.files[dumpID]); got != "CREATE TABLE public.t (id integer);\nCOPY public.t (id) FROM stdin;\n1\n\\.\n" {
		t.Errorf("the PostgreSQL dump is %q", got)
	}
}

func TestExportDatabaseFailsWhenTheDumpOrTheUploadFails(t *testing.T) {
	d, f, up := dumpDeps(t)
	f.Rules = []execx.Rule{{Prefix: podmanOf(mariaServerKey) + "exec cf-mariadb-" + mariaServerKey + " mariadb-dump", Err: errors.New("mariadb-dump: Got error: 1045")}}
	job, err := d.ExportDatabase(exportDatabaseRequest("mariadb"))
	if err := run(t)(job, err); err == nil || !strings.Contains(err.Error(), "1045") {
		t.Errorf("error %v", err)
	}

	f.Rules = []execx.Rule{{Prefix: podmanOf(mariaServerKey) + "exec cf-mariadb-" + mariaServerKey + " mariadb-dump", Output: strings.Repeat("INSERT INTO t VALUES (1);\n", 1000)}}
	up.fail = errors.New("panel: status 507")
	job, err = d.ExportDatabase(exportDatabaseRequest("mariadb"))
	if err := run(t)(job, err); err == nil || !strings.Contains(err.Error(), "507") {
		t.Errorf("error %v", err)
	}
}

func TestExportDatabaseRefusesBadRequests(t *testing.T) {
	d, _, _ := dumpDeps(t)
	for name, change := range map[string]func(r *agentv1.ExportDatabaseRequest){
		"a database of a different user": func(r *agentv1.ExportDatabaseRequest) { r.Name = "other_db" },
		"a Valkey database":              func(r *agentv1.ExportDatabaseRequest) { r.Engine = "valkey" },
		"no dump":                        func(r *agentv1.ExportDatabaseRequest) { r.DumpId = "" },
		"no database server":             func(r *agentv1.ExportDatabaseRequest) { r.DatabaseServer = "" },
		"a different Unix user":          func(r *agentv1.ExportDatabaseRequest) { r.UnixUser, r.Name = "other_x7k2", "other_x7k2_shop" },
	} {
		req := exportDatabaseRequest("mariadb")
		change(req)
		if _, err := d.ExportDatabase(req); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	d.Dumps = nil
	if _, err := d.ExportDatabase(exportDatabaseRequest("mariadb")); err == nil {
		t.Error("an agent with no panel connection accepted an export")
	}
}

// dumpPanel gives the PanelDownload of an import test: the panel has the dump file content.
func dumpPanel(t *testing.T, d *Deps, content []byte) {
	t.Helper()
	d.PanelDownload = func(_ context.Context, path string, w io.Writer) (int64, error) {
		if path != "/api/agent/v1/database-dumps/"+dumpID+"/file" {
			t.Errorf("the agent downloads %s", path)
		}
		n, err := w.Write(content)
		return int64(n), err
	}
}

func gzipped(s string) []byte {
	var b bytes.Buffer
	gz := gzip.NewWriter(&b)
	gz.Write([]byte(s))
	gz.Close()
	return b.Bytes()
}

func importDumpRequest(engine string, size int, add bool) *agentv1.ImportDatabaseRequest {
	server := mariaServerID
	if engine == "postgresql" {
		server = pgServerID
	}
	return &agentv1.ImportDatabaseRequest{JobId: jobID, DumpId: dumpID, SizeBytes: int64(size), WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: engine, Name: "acme_x7k2_shop", DatabaseServer: server, Add: add}
}

// callWith gives the last command that contains part, and its stdin. The first command of
// the temporary user of a restore is its check ("SELECT 1;").
func callWith(f *execx.Fake, part string) (string, string) {
	for i := len(f.Calls) - 1; i >= 0; i-- {
		if strings.Contains(f.Calls[i], part) {
			return f.Calls[i], f.Inputs[i]
		}
	}
	return "", ""
}

func TestImportDatabaseLoadsAMariaDBDumpFileAsAUserOfTheDatabase(t *testing.T) {
	d, f, _ := dumpDeps(t)
	file := gzipped("CREATE DATABASE `shop`;\nUSE `shop`;\nCREATE TABLE t (id int);\n/*!50013 DEFINER=`root`@`%` SQL SECURITY DEFINER */\nINSERT INTO t VALUES (1);\n")
	dumpPanel(t, d, file)
	job, err := d.ImportDatabase(importDumpRequest("mariadb", len(file), false))
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	if job.Key != websiteID || !job.Long || !slices.Equal(stepNames(job), []string{"Get the dump", "Load dump"}) {
		t.Errorf("key %q, long %v, steps %v", job.Key, job.Long, stepNames(job))
	}
	// "Replace": the database is empty first.
	if all := strings.Join(f.Inputs, ""); !strings.Contains(all, "DROP DATABASE IF EXISTS `acme_x7k2_shop`;") {
		t.Errorf("the import did not empty the database:\n%s", all)
	}
	client, in := callWith(f, "mariadb --sandbox --user=cfdefiner_")
	if client == "" || !strings.HasSuffix(client, "--batch acme_x7k2_shop") {
		t.Fatalf("calls:\n%s", strings.Join(f.Calls, "\n"))
	}
	if strings.Contains(in, "\nUSE `shop`") || strings.Contains(in, "\nCREATE DATABASE") || strings.Contains(in, "DEFINER=") || !strings.Contains(in, "INSERT INTO t VALUES (1);") {
		t.Errorf("the client got:\n%s", in)
	}
	// The worker removes the file after the load.
	if _, err := os.Stat(d.dumpFile(dumpID)); !os.IsNotExist(err) {
		t.Errorf("the dump file stays: %v", err)
	}

	// "Add": the database keeps its data.
	d, f, _ = dumpDeps(t)
	dumpPanel(t, d, file)
	job, err = d.ImportDatabase(importDumpRequest("mariadb", len(file), true))
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	if all := strings.Join(f.Inputs, ""); strings.Contains(all, "DROP DATABASE") {
		t.Errorf("an import with add emptied the database:\n%s", all)
	}
}

func TestImportDatabaseLoadsAPlainPostgreSQLDumpInRestrictedMode(t *testing.T) {
	d, f, _ := dumpDeps(t)
	dump := "\\restrict dumpkey\nSET statement_timeout = 0;\nCREATE EXTENSION IF NOT EXISTS postgis WITH SCHEMA public;\nCOMMENT ON EXTENSION postgis IS 'PostGIS geometry and geography spatial types and functions';\nCREATE TABLE public.t (v text);\nCOPY public.t (v) FROM stdin;\n\\restrict-in-the-data\n\\.\n\\unrestrict dumpkey\n"
	file := gzipped(dump)
	dumpPanel(t, d, file)
	req := importDumpRequest("postgresql", len(file), true)
	req.Extensions = []string{"postgis"}
	job, err := d.ImportDatabase(req)
	if err := run(t)(job, err); err != nil {
		t.Fatal(err)
	}
	all := strings.Join(f.Inputs, "")
	if strings.Contains(all, "DROP SCHEMA IF EXISTS public CASCADE;") {
		t.Errorf("an import with add emptied the database:\n%s", all)
	}
	made, load := strings.Index(all, `CREATE EXTENSION IF NOT EXISTS "postgis" WITH SCHEMA public;`), strings.Index(all, "CREATE TABLE public.t")
	if made < 0 || load < made {
		t.Errorf("the superuser does not make the extension before the load:\n%s", all)
	}
	client, in := callWith(f, "psql --host=127.0.0.1 --username=cfrestore_")
	if !strings.HasSuffix(client, "--no-psqlrc --quiet --set=ON_ERROR_STOP=1 --file=-") {
		t.Errorf("the client is %q", client)
	}
	// The superuser made postgis: the role of the database does not make it again or change
	// its comment.
	want := regexp.MustCompile(`^\\restrict [0-9a-f]{32}\nSET ROLE "acme_x7k2_shop:rw";\nBEGIN;\nSET statement_timeout = 0;\nCREATE TABLE public.t \(v text\);\nCOPY public.t \(v\) FROM stdin;\n\\restrict-in-the-data\n\\.\n\nCOMMIT;\n$`)
	if !want.MatchString(in) {
		t.Errorf("the client got:\n%s", in)
	}

	// A dump that makes postgis, for a database that does not have it.
	d, _, _ = dumpDeps(t)
	dumpPanel(t, d, file)
	job, err = d.ImportDatabase(importDumpRequest("postgresql", len(file), true))
	if err := run(t)(job, err); err == nil || !strings.Contains(err.Error(), "Turn on postgis for the database") {
		t.Errorf("error %v", err)
	}
}

func TestImportDatabaseConvertsACustomPostgreSQLDumpToSQL(t *testing.T) {
	sql := "CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public;\nCOMMENT ON EXTENSION vector IS 'vector data type and ivfflat and hnsw access methods';\nCREATE TABLE public.items (id integer, emb public.vector(3));\n"
	for _, add := range []bool{false, true} {
		d, f, _ := dumpDeps(t)
		f.Rules = append(f.Rules, execx.Rule{Prefix: "runuser ", Input: "PGDMP", Output: sql})
		file := gzipped("PGDMP-custom")
		dumpPanel(t, d, file)
		req := importDumpRequest("postgresql", len(file), add)
		req.Extensions = []string{"vector"}
		job, err := d.ImportDatabase(req)
		if err := run(t)(job, err); err != nil {
			t.Fatal(err)
		}
		// pg_restore writes the SQL of the archive, and does not connect to the database.
		convert, in := callWith(f, " pg_restore ")
		if in != "PGDMP-custom" || !strings.HasSuffix(convert, " pg_restore --no-owner --no-privileges --file=-") {
			t.Errorf("add %v: pg_restore is %q with %q", add, convert, in)
		}
		client, in := callWith(f, "psql --host=127.0.0.1 --username=cfrestore_")
		want := regexp.MustCompile(`^\\restrict [0-9a-f]{32}\nSET ROLE "acme_x7k2_shop:rw";\nBEGIN;\nCREATE TABLE public.items \(id integer, emb public.vector\(3\)\);\n\nCOMMIT;\n$`)
		if !strings.HasSuffix(client, "--set=ON_ERROR_STOP=1 --file=-") || !want.MatchString(in) {
			t.Errorf("add %v: the client is %q with:\n%s", add, client, in)
		}
		emptied := strings.Contains(strings.Join(f.Inputs, ""), "DROP SCHEMA IF EXISTS public CASCADE;")
		if emptied == add {
			t.Errorf("add %v: emptied %v", add, emptied)
		}
	}

	// A damaged archive: the error of pg_restore.
	d, f, _ := dumpDeps(t)
	f.Rules = append(f.Rules, execx.Rule{Prefix: "runuser ", Input: "PGDMP", Err: errors.New("pg_restore: error: could not read from input file: end of file")})
	file := gzipped("PGDMP-custom")
	dumpPanel(t, d, file)
	job, err := d.ImportDatabase(importDumpRequest("postgresql", len(file), true))
	if err := run(t)(job, err); err == nil || !strings.Contains(err.Error(), "could not read from input file") {
		t.Errorf("error %v", err)
	}

	// A MariaDB database does not take a custom dump.
	d, _, _ = dumpDeps(t)
	dumpPanel(t, d, file)
	job, err = d.ImportDatabase(importDumpRequest("mariadb", len(file), true))
	if err := run(t)(job, err); err == nil || !strings.Contains(err.Error(), "custom format") {
		t.Errorf("error %v", err)
	}
}

func TestImportDatabaseRefusesAFileWithADifferentSize(t *testing.T) {
	file := gzipped("CREATE TABLE t (id int);\n")
	for _, size := range []int{len(file) - 1, len(file) + 1} {
		d, f, _ := dumpDeps(t)
		dumpPanel(t, d, file)
		job, err := d.ImportDatabase(importDumpRequest("mariadb", size, false))
		if err := run(t)(job, err); err == nil {
			t.Errorf("size %d: the import accepted a file of %d bytes", size, len(file))
		}
		if all := strings.Join(f.Inputs, ""); strings.Contains(all, "DROP DATABASE") {
			t.Errorf("size %d: the database lost its data", size)
		}
		if _, err := os.Stat(d.dumpFile(dumpID)); !os.IsNotExist(err) {
			t.Errorf("size %d: the dump file stays: %v", size, err)
		}
	}
}

func TestImportDatabaseRefusesBadDumpRequests(t *testing.T) {
	d, _, _ := dumpDeps(t)
	for name, change := range map[string]func(r *agentv1.ImportDatabaseRequest){
		"a database of a different user": func(r *agentv1.ImportDatabaseRequest) { r.Name = "other_db" },
		"a Valkey database":              func(r *agentv1.ImportDatabaseRequest) { r.Engine = "valkey" },
		"no size":                        func(r *agentv1.ImportDatabaseRequest) { r.SizeBytes = 0 },
		"an archive too":                 func(r *agentv1.ImportDatabaseRequest) { r.ImportId, r.Path = importID, "a.sql" },
		"extensions of MariaDB":          func(r *agentv1.ImportDatabaseRequest) { r.Extensions = []string{"postgis"} },
		"a different Unix user":          func(r *agentv1.ImportDatabaseRequest) { r.UnixUser, r.Name = "other_x7k2", "other_x7k2_shop" },
	} {
		req := importDumpRequest("mariadb", 10, false)
		change(req)
		if _, err := d.ImportDatabase(req); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	req := importDumpRequest("postgresql", 10, false)
	req.Extensions = []string{"adminpack"}
	if _, err := d.ImportDatabase(req); err == nil {
		t.Error("an extension that is not in the list was accepted")
	}
}

// A line of the data of a COPY statement and a long line stay as they are.
func TestPgPlainDumpRemovesOnlyTheRestrictCommands(t *testing.T) {
	long := strings.Repeat("x", 100<<10)
	in := "\\restrict a\n" + long + "\n  \\unrestrict a\ncopy t (v) from stdin;\n\\unrestrict b\n\\.\nSELECT 1;\n\\unrestrict c"
	out, err := io.ReadAll(pgPlainDump(strings.NewReader(in), "db:rw", "k", nil))
	if err != nil {
		t.Fatal(err)
	}
	want := "\\restrict k\nSET ROLE \"db:rw\";\nBEGIN;\n" + long + "\ncopy t (v) from stdin;\n\\unrestrict b\n\\.\nSELECT 1;\n\nCOMMIT;\n"
	if string(out) != want {
		t.Errorf("got %q", string(out)[len(string(out))-80:])
	}
}

// A dump of pg_dump with owners and privileges loads as the role of the database: the import
// removes the statements of the owners and the privileges, as pg_restore --no-owner
// --no-privileges does. The same text in the body of a function or in the data of a COPY
// statement stays.
func TestPgPlainDumpRemovesTheOwnersAndThePrivileges(t *testing.T) {
	in := strings.Join([]string{
		"SET SESSION AUTHORIZATION alice;",
		"CREATE TABLE public.orders (id integer, note text DEFAULT 'GRANT $$');",
		"ALTER TABLE public.orders OWNER TO alice;",
		"ALTER FUNCTION public.f(a integer) OWNER TO alice;\r",
		"GRANT SELECT ON TABLE public.orders TO bob;",
		"REVOKE ALL ON SCHEMA public FROM PUBLIC;",
		"ALTER DEFAULT PRIVILEGES FOR ROLE alice IN SCHEMA public GRANT SELECT ON TABLES TO bob;",
		"RESET SESSION AUTHORIZATION;",
		"CREATE FUNCTION public.setup() RETURNS void",
		"    LANGUAGE sql",
		"    AS $_$",
		"GRANT SELECT ON public.orders TO reporting;",
		"ALTER TABLE public.orders OWNER TO alice;",
		"$_$;",
		"CREATE FUNCTION public.g() RETURNS text LANGUAGE sql AS $$SELECT 'x'$$;",
		"COPY public.orders (id, note) FROM stdin;",
		"1\tGRANT ALL ON x TO y;",
		"\\.",
		"  GRANT SELECT ON TABLE public.orders TO carol;",
		"GRANT SELECT ON TABLE public.orders",
		"    TO carol;",
		"ALTER TABLE public.orders ADD COLUMN owner text;",
		"GRANT SELECT ON TABLE public.orders TO dave;",
	}, "\n") + "\n"
	out, err := io.ReadAll(pgPlainDump(strings.NewReader(in), "db:rw", "k", nil))
	if err != nil {
		t.Fatal(err)
	}
	want := "\\restrict k\nSET ROLE \"db:rw\";\nBEGIN;\n" + strings.Join([]string{
		"CREATE TABLE public.orders (id integer, note text DEFAULT 'GRANT $$');",
		"CREATE FUNCTION public.setup() RETURNS void",
		"    LANGUAGE sql",
		"    AS $_$",
		"GRANT SELECT ON public.orders TO reporting;",
		"ALTER TABLE public.orders OWNER TO alice;",
		"$_$;",
		"CREATE FUNCTION public.g() RETURNS text LANGUAGE sql AS $$SELECT 'x'$$;",
		"COPY public.orders (id, note) FROM stdin;",
		"1\tGRANT ALL ON x TO y;",
		"\\.",
		// Not a statement of pg_dump: psql refuses it, and the load stops.
		"  GRANT SELECT ON TABLE public.orders TO carol;",
		"GRANT SELECT ON TABLE public.orders",
		"    TO carol;",
		"ALTER TABLE public.orders ADD COLUMN owner text;",
	}, "\n") + "\n\nCOMMIT;\n"
	if string(out) != want {
		t.Errorf("got:\n%s\nwant:\n%s", out, want)
	}
}

// A dump of pg_dump of a database with PostGIS, pgvector and hstore, also with --no-owner. The
// superuser made postgis and vector, so the role of the database cannot make them again,
// change their comments, remove them or add rows to spatial_ref_sys. The role made hstore.
func TestPgPlainDumpLeavesOutTheExtensionsOfTheSuperuser(t *testing.T) {
	in := strings.Join([]string{
		"\\restrict abc",
		"SET client_encoding = 'UTF8';",
		"DROP EXTENSION IF EXISTS postgis;",
		"CREATE EXTENSION IF NOT EXISTS hstore WITH SCHEMA public;",
		"COMMENT ON EXTENSION hstore IS 'data type for storing sets of (key, value) pairs';",
		"CREATE EXTENSION IF NOT EXISTS postgis WITH SCHEMA public;",
		"COMMENT ON EXTENSION postgis IS 'PostGIS geometry and geography spatial types and functions';",
		`CREATE EXTENSION IF NOT EXISTS "vector" WITH SCHEMA public;`,
		"COMMENT ON EXTENSION vector IS 'vector data type and ivfflat and hnsw access methods';",
		"COMMENT ON EXTENSION plpgsql IS 'PL/pgSQL procedural language';",
		"CREATE FUNCTION public.f() RETURNS void LANGUAGE sql AS $$",
		"COMMENT ON EXTENSION postgis IS 'in a function';",
		"$$;",
		"CREATE TABLE public.places (id integer, geom public.geometry(Point,4326), emb public.vector(3));",
		"COPY public.places (id, geom, emb) FROM stdin;",
		"1\t0101000020E6100000000000000000F03F0000000000000040\t[1,2,3]",
		"COMMENT ON EXTENSION vector IS 'in the data';",
		"\\.",
		"COPY public.spatial_ref_sys (srid, auth_name, auth_srid, srtext, proj4text) FROM stdin;",
		"990001\tcustom\t990001\t\t+proj=longlat +datum=WGS84 +no_defs",
		"\\.",
		"SELECT pg_catalog.setval('public.places_id_seq', 1, true);",
		"\\unrestrict abc",
	}, "\n") + "\n"
	out, err := io.ReadAll(pgPlainDump(strings.NewReader(in), "db:rw", "k", []string{"hstore", "postgis", "vector"}))
	if err != nil {
		t.Fatal(err)
	}
	want := "\\restrict k\nSET ROLE \"db:rw\";\nBEGIN;\n" + strings.Join([]string{
		"SET client_encoding = 'UTF8';",
		"CREATE EXTENSION IF NOT EXISTS hstore WITH SCHEMA public;",
		"COMMENT ON EXTENSION hstore IS 'data type for storing sets of (key, value) pairs';",
		"CREATE FUNCTION public.f() RETURNS void LANGUAGE sql AS $$",
		"COMMENT ON EXTENSION postgis IS 'in a function';",
		"$$;",
		"CREATE TABLE public.places (id integer, geom public.geometry(Point,4326), emb public.vector(3));",
		"COPY public.places (id, geom, emb) FROM stdin;",
		"1\t0101000020E6100000000000000000F03F0000000000000040\t[1,2,3]",
		"COMMENT ON EXTENSION vector IS 'in the data';",
		"\\.",
		"SELECT pg_catalog.setval('public.places_id_seq', 1, true);",
	}, "\n") + "\n\nCOMMIT;\n"
	if string(out) != want {
		t.Errorf("got:\n%s\nwant:\n%s", out, want)
	}

	// The database does not have postgis: the dump stops before psql gets the statement.
	out, err = io.ReadAll(pgPlainDump(strings.NewReader(in), "db:rw", "k", []string{"hstore", "vector"}))
	if err == nil || !strings.Contains(err.Error(), "the dump makes the extension postgis") || strings.Contains(string(out), "COMMIT") {
		t.Errorf("error %v, output:\n%s", err, out)
	}
}

// psql gets COMMIT only after the last line of a complete dump.
func TestPgPlainDumpCommitsOnlyACompleteDump(t *testing.T) {
	broken := io.MultiReader(strings.NewReader("CREATE TABLE t (id int);\n"), iotest.ErrReader(errors.New("gzip: invalid checksum")))
	out, err := io.ReadAll(pgPlainDump(broken, "db:rw", "k", nil))
	if err == nil || err.Error() != "gzip: invalid checksum" || strings.Contains(string(out), "COMMIT") {
		t.Errorf("a failed input: error %v, output:\n%s", err, out)
	}
	out, err = io.ReadAll(pgPlainDump(strings.NewReader("COPY t (v) FROM stdin;\nrow\n"), "db:rw", "k", nil))
	if err == nil || !strings.Contains(err.Error(), "COPY") || strings.Contains(string(out), "COMMIT") {
		t.Errorf("data with no end: error %v, output:\n%s", err, out)
	}
	out, err = io.ReadAll(pgPlainDump(strings.NewReader("SELECT 1;"), "db:rw", "k", nil))
	if err != nil || string(out) != "\\restrict k\nSET ROLE \"db:rw\";\nBEGIN;\nSELECT 1;\nCOMMIT;\n" {
		t.Errorf("a last line with no line end: error %v, output %q", err, out)
	}
}

func TestPgExtensionLine(t *testing.T) {
	for _, c := range []struct{ line, verb, name string }{
		{"CREATE EXTENSION IF NOT EXISTS postgis WITH SCHEMA public;", "CREATE", "postgis"},
		{"CREATE EXTENSION vector;", "CREATE", "vector"},
		{`CREATE EXTENSION IF NOT EXISTS "Odd""Name" WITH SCHEMA public;`, "CREATE", `Odd"Name`},
		{"COMMENT ON EXTENSION postgis IS 'PostGIS';", "COMMENT", "postgis"},
		{"DROP EXTENSION IF EXISTS vector;", "DROP", "vector"},
		{"DROP EXTENSION postgis CASCADE;", "DROP", "postgis"},
		{"DROP EXTENSION postgis, vector;", "DROP", "postgis,"},
		{"COMMENT ON EXTENSION postgis IS 'two", "", ""},
		{"CREATE TABLE postgis (id int);", "", ""},
	} {
		if verb, name := pgExtensionLine([]byte(c.line)); verb != c.verb || name != c.name {
			t.Errorf("pgExtensionLine(%q) = %q, %q, want %q, %q", c.line, verb, name, c.verb, c.name)
		}
	}
}

func TestPgDollarQuote(t *testing.T) {
	for _, c := range []struct{ line, open, want string }{
		{"    AS $$", "", "$$"},
		{"    AS $_$", "", "$_$"},
		{"AS $body$ BEGIN", "", "$body$"},
		{"SELECT 1$$;", "$$", ""},
		{"SELECT 1$$ still open", "$_$", "$_$"},
		{"$_$;", "$_$", ""},
		{"AS $$SELECT 1$$;", "", ""},
		{"SELECT $1, $2 FROM t;", "", ""},
		{"CREATE TABLE a$b$c (id int);", "", ""},
		{"SELECT '$$' AS x;", "", ""},
		{`SELECT "a$$b" FROM t;`, "", ""},
		{"SELECT 1; -- $$", "", ""},
		{"SELECT 'it''s', $q$", "", "$q$"},
	} {
		if got := pgDollarQuote([]byte(c.line), c.open); got != c.want {
			t.Errorf("pgDollarQuote(%q, %q) = %q, want %q", c.line, c.open, got, c.want)
		}
	}
}

// The export of a database of a pack is the output of the operation "dump" of the image, with
// gzip. The first line of stdin names the database.
func TestExportDatabaseOfAPackEngine(t *testing.T) {
	d, f := paritySite(t)
	manage := withMySQLPack(t, d, f)
	newFirewall(t, d)
	create := &agentv1.CreateDatabaseRequest{JobId: jobID2, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: "mysql", Name: "acme_x7k2_shop",
		User: "acme_x7k2_shop", Password: "Abcdefghijklmnop1234", Access: "website", DatabaseServer: packServer()}
	if err := run(t)(d.CreateDatabase(create)); err != nil {
		t.Fatal(err)
	}
	up := &fakeDumps{}
	d.Dumps = up
	f.Calls, f.Inputs = nil, nil
	req := &agentv1.ExportDatabaseRequest{JobId: jobID, DumpId: dumpID, WebsiteId: websiteID, UnixUser: "acme_x7k2", Engine: "mysql", Name: "acme_x7k2_shop", DatabaseServer: packServerID}
	if err := run(t)(d.ExportDatabase(req)); err != nil {
		t.Fatal(err)
	}
	if got := gunzip(t, up.files[dumpID]); got != "-- MySQL dump\n" {
		t.Errorf("the dump is %q", got)
	}
	if got := inputsOf(f, manage+"dump"); got != `{"name":"acme_x7k2_shop"}`+"\n" {
		t.Errorf("dump: stdin = %q", got)
	}
}
