package actions

import (
	"context"
	"errors"
	"fmt"
	"regexp"
	"slices"
	"strings"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The extensions of a database (docs/databases.md). A user turns on an extension of the set
// postgresExtensions of schema/input-rules.json for one PostgreSQL database. The users of the
// websites are not superusers, so the agent makes the extensions.
//
// Some extensions need a superuser (pgSuperuserExtensions). The user of a restore cannot make
// them, so a dump does not have them. Before a restore loads a dump, the agent makes them
// again as the superuser.

// extensionDriver is the capability of an engine with extensions for each database:
// PostgreSQL.
type extensionDriver interface {
	sqlDriver
	// extensionsSQL makes each extension of add and removes each extension of remove, in the
	// database name, in one transaction.
	extensionsSQL(name string, add, remove []string) string
	// dumpExtensionsSQL gives the query of the extensions of the database name that a dump
	// does not have. The output has one name on each line.
	dumpExtensionsSQL(name string) string
}

// extensionDriverOf gives the driver of an engine with extensions.
func extensionDriverOf(engine string) (extensionDriver, bool) {
	drv, ok := engineDrivers[engine].(extensionDriver)
	return drv, ok
}

// checkExtensions checks a list of extensions from the panel. Each name is then safe in SQL.
func checkExtensions(names []string) error {
	var errs []error
	for i, n := range names {
		if err := validate.PostgresExtension(n); err != nil {
			errs = append(errs, err)
		} else if slices.Contains(names[:i], n) {
			errs = append(errs, fmt.Errorf("the extension %s is in the list more than one time", n))
		}
	}
	return errors.Join(errs...)
}

// checkCreateExtensions checks the extensions of a new database.
func checkCreateExtensions(engine string, names []string) error {
	if len(names) == 0 {
		return nil
	}
	if _, ok := extensionDriverOf(engine); !ok {
		return fmt.Errorf("%s has no extensions", engineLabel(engine))
	}
	return checkExtensions(names)
}

// SetDatabaseExtensions turns on and turns off the extensions of a database. The change is one
// transaction: when one statement fails, the database keeps all its extensions.
func (d *Deps) SetDatabaseExtensions(req *agentv1.SetDatabaseExtensionsRequest) (jobs.Job, error) {
	unixUser, name, engine := req.GetUnixUser(), req.GetName(), req.GetEngine()
	add, remove := req.GetExtensions(), req.GetRemove()
	_, serverErr := serverKey(req.GetDatabaseServer())
	errs := []error{validate.ID(req.GetWebsiteId()), validate.TenantDatabaseName(unixUser, name), serverErr, checkEngine(engine), checkExtensions(add), checkExtensions(remove)}
	for _, n := range remove {
		if slices.Contains(add, n) {
			errs = append(errs, fmt.Errorf("the extension %s is in the list and in the list to remove", n))
		}
	}
	if err := errors.Join(errs...); err != nil {
		return jobs.Job{}, err
	}
	drv, ok := extensionDriverOf(engine)
	if !ok {
		return jobs.Job{}, fmt.Errorf("%s has no extensions", engineLabel(engine))
	}
	return jobs.Job{ID: req.GetJobId(), Key: req.GetWebsiteId(), Steps: []jobs.Step{
		{Name: "Set extensions", Do: func(ctx context.Context) error {
			srv, err := d.serverFor(req.GetWebsiteId(), req.GetCustomer(), req.GetDatabaseServer(), engine)
			if err != nil {
				return err
			}
			_, err = d.sql(ctx, srv, drv.extensionsSQL(name, add, remove))
			return extensionError(err)
		}},
	}}, nil
}

// makeExtensions makes the extensions of a database. It does nothing for an engine with no
// extensions.
func (d *Deps) makeExtensions(ctx context.Context, s dbServer, name string, names []string) error {
	drv, ok := extensionDriverOf(s.Engine)
	if !ok || len(names) == 0 {
		return nil
	}
	_, err := d.sql(ctx, s, drv.extensionsSQL(name, names, nil))
	return extensionError(err)
}

// dumpExtensions gives the extensions of a database that a dump of it does not have. A
// restore makes them before it loads the dump.
func (d *Deps) dumpExtensions(ctx context.Context, s dbServer, name string) ([]string, error) {
	drv, ok := extensionDriverOf(s.Engine)
	if !ok {
		return nil, nil
	}
	out, err := d.sql(ctx, s, drv.dumpExtensionsSQL(name))
	if err != nil {
		return nil, err
	}
	// The output also has the message of \connect. Only the names of the set stay.
	var names []string
	for _, line := range strings.Split(out, "\n") {
		if n := strings.TrimSpace(line); validate.PostgresExtension(n) == nil && !slices.Contains(names, n) {
			names = append(names, n)
		}
	}
	return names, nil
}

// copyExtensions makes the extensions of the database fromName that a dump does not have in
// the database toName, before a copy loads the dump into it.
func (d *Deps) copyExtensions(ctx context.Context, from dbServer, fromName string, to dbServer, toName string) error {
	names, err := d.dumpExtensions(ctx, from, fromName)
	if err != nil {
		return err
	}
	return d.makeExtensions(ctx, to, toName, names)
}

var (
	pgDependsRE = regexp.MustCompile(`cannot drop extension (\S+) because other objects depend on it`)
	pgDetailRE  = regexp.MustCompile(`(?m)DETAIL:\s+(.+)$`)
)

// extensionError gives a clear error when objects of the database use an extension that the
// user turned off. The error of psql has the details of the server, so the panel does not show
// it to the user (JobResource::INTERNAL).
func extensionError(err error) error {
	if err == nil {
		return nil
	}
	m := pgDependsRE.FindStringSubmatch(err.Error())
	if m == nil {
		return err
	}
	detail := ""
	if dm := pgDetailRE.FindStringSubmatch(err.Error()); dm != nil {
		detail = ": " + strings.TrimSpace(dm[1])
	}
	return fmt.Errorf("objects of the database use the extension %s, so the database keeps its extensions%s. Remove these objects first, then turn off the extension", m[1], detail)
}
