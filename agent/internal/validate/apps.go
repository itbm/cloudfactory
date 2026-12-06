package validate

import (
	"fmt"
	"slices"
	"strings"
)

// The checks of the sets of an app pack (cf-app/1). The rules and the limits are in
// rules_gen.go.

// AppRuntime checks a runtime of an app: a value of the set "appRuntimes".
func AppRuntime(s string) error { return inSet("runtime", s, appRuntimes) }

// AppField checks a value that the panel asks for: a value of the set "appFields".
func AppField(s string) error { return inSet("field", s, appFields) }

// AppPHPExtension checks a PHP extension of an app: a value of the set "appPhpExtensions".
func AppPHPExtension(s string) error { return inSet("PHP extension", s, appPhpExtensions) }

// IsAppPlaceholder reports whether a placeholder, for example "database.host", is in the set
// "appPlaceholders". {secret.NAME} is not in the set: the secrets of the app give it.
func IsAppPlaceholder(s string) bool { return slices.Contains(appPlaceholders, s) }

// IsAppDatabase reports whether an engine is a built-in engine of an app or "none" (the set
// "appDatabases").
func IsAppDatabase(s string) bool { return slices.Contains(appDatabases, s) }

// AppRuntimes gives the number of runtimes that an app can have: one of each runtime of the
// set "appRuntimes".
func AppRuntimes() int { return len(appRuntimes) }

// AppFields gives the number of values that the panel can ask for.
func AppFields() int { return len(appFields) }

// AppPHPExtensions gives the number of PHP extensions that an app can ask for.
func AppPHPExtensions() int { return len(appPhpExtensions) }

// IsPHPRuntime reports whether a runtime is a built-in PHP runtime (the set "phpRuntimes").
func IsPHPRuntime(s string) bool { return slices.Contains(phpRuntimes, s) }

// ReservedAppName reports whether an app pack cannot have the name: the panel installs the
// app itself (the set "reservedAppNames").
func ReservedAppName(s string) bool { return slices.Contains(reservedAppNames, s) }

func inSet(what, s string, set []string) error {
	if !slices.Contains(set, s) {
		return fmt.Errorf("the %s %q is not known; use one of %s", what, s, strings.Join(set, ", "))
	}
	return nil
}
