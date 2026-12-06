package actions

import (
	"context"
	"errors"
	"fmt"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/jobs"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The object cache of a WordPress site (docs/wordpress.md#object-cache). The plugin Redis
// Object Cache keeps the results of the database queries of WordPress in a Valkey database of
// the website. The panel makes the database with its own user and password. The agent writes
// the connection to a block of wp-config.php between two marks, so that it can change and
// remove the block again. With WP_REDIS_GRACEFUL, WordPress continues with no object cache when
// Valkey is not available: without it, the drop-in of version 3 stops each page.

const (
	// objectCachePlugin is the slug of Redis Object Cache on WordPress.org.
	objectCachePlugin = "redis-cache"
	objectCacheBegin  = "// BEGIN Cloudfactory object cache. The panel writes these lines (docs/wordpress.md#object-cache)."
	objectCacheEnd    = "// END Cloudfactory object cache"
	// objectCacheUndoLimit is the time of the undo after a failed change.
	objectCacheUndoLimit = 5 * time.Minute
)

// objectCacheBlock finds the block of the panel in wp-config.php, with the line break after it.
var objectCacheBlock = regexp.MustCompile(`(?m)^[ \t]*// BEGIN Cloudfactory object cache\b[^\n]*\n(?:[^\n]*\n)*?[ \t]*// END Cloudfactory object cache[^\n]*(?:\n|$)`)

// objectCacheSettings finds a definition of a setting of Redis Object Cache that selects the
// Valkey server, the database, the client or the failure mode. When wp-config.php has one
// outside the block of the panel, the first definition wins in PHP, so the agent does not turn
// on the object cache.
var objectCacheSettings = regexp.MustCompile(`\b(?i:define)\s*\(\s*['"](WP_REDIS_(?:HOST|PORT|DATABASE|PASSWORD|USERNAME|SCHEME|PATH|SERVERS|CLUSTER|SHARDS|SENTINEL|CLIENT|GRACEFUL|DISABLED))['"]`)

// wpSettingsEnd finds the end of the settings in wp-config.php: the comment of the template of
// WordPress, or the line that loads wp-settings.php. The settings of the object cache must be
// before it, because wp-settings.php loads the drop-in.
var wpSettingsEnd = []*regexp.Regexp{
	regexp.MustCompile(`(?m)^[^\n]*That's all, stop editing`),
	regexp.MustCompile(`(?m)^[^\n]*\brequire(?:_once)?\s*\(?\s*ABSPATH\s*\.\s*['"]wp-settings\.php['"]`),
}

// objectCacheLines are the settings of the object cache in the block of the panel: the Valkey
// database of the website, or WP_REDIS_DISABLED for a site with no Valkey database. The user
// name has only letters, digits and "_", and the password only letters and digits, so they
// need no escape in single quotes.
func objectCacheLines(user, password string, port int32, number int) []string {
	if user == "" {
		return []string{"define( 'WP_REDIS_DISABLED', true );"}
	}
	return []string{
		"define( 'WP_REDIS_HOST', '" + quadlet.ValkeyHost + "' );",
		"define( 'WP_REDIS_PORT', " + strconv.Itoa(int(port)) + " );",
		"define( 'WP_REDIS_DATABASE', " + strconv.Itoa(number) + " );",
		"define( 'WP_REDIS_PASSWORD', array( '" + user + "', '" + password + "' ) );",
		"define( 'WP_REDIS_GRACEFUL', true );",
	}
}

// foreignObjectCacheSetting gives the first setting of the object cache that wp-config.php
// defines outside the block of the panel, or "". A line in a comment does not count.
func foreignObjectCacheSetting(config string) string {
	for _, line := range strings.Split(objectCacheBlock.ReplaceAllString(config, ""), "\n") {
		t := strings.TrimSpace(line)
		if strings.HasPrefix(t, "//") || strings.HasPrefix(t, "#") || strings.HasPrefix(t, "*") || strings.HasPrefix(t, "/*") {
			continue
		}
		if m := objectCacheSettings.FindStringSubmatch(t); m != nil {
			return m[1]
		}
	}
	return ""
}

// setWPConfigObjectCache gives wp-config.php with the block of the panel and these lines. A
// block that is there already gets the new lines. A new block goes before the end of the
// settings.
func setWPConfigObjectCache(config string, lines []string) (string, error) {
	if name := foreignObjectCacheSetting(config); name != "" {
		return "", fmt.Errorf("wp-config.php sets %s already. Remove the settings WP_REDIS_ of the connection from wp-config.php, and try again", name)
	}
	return putObjectCacheBlock(config, lines)
}

// putObjectCacheBlock gives wp-config.php with the block of the panel and these lines.
func putObjectCacheBlock(config string, lines []string) (string, error) {
	block := objectCacheBegin + "\n" + strings.Join(lines, "\n") + "\n" + objectCacheEnd + "\n"
	if loc := objectCacheBlock.FindStringIndex(config); loc != nil {
		return config[:loc[0]] + block + config[loc[1]:], nil
	}
	for _, re := range wpSettingsEnd {
		if loc := re.FindStringIndex(config); loc != nil {
			return config[:loc[0]] + block + "\n" + config[loc[0]:], nil
		}
	}
	return "", errors.New("the agent cannot find the end of the settings in wp-config.php: the line that loads wp-settings.php")
}

// removeWPConfigObjectCache gives wp-config.php with no block of the panel, and with no empty
// line that the block added.
func removeWPConfigObjectCache(config string) string {
	loc := objectCacheBlock.FindStringIndex(config)
	if loc == nil {
		return config
	}
	end := loc[1]
	if strings.HasPrefix(config[end:], "\n") {
		end++
	}
	return config[:loc[0]] + config[end:]
}

// wpConfigPaths gives the two places of wp-config.php of a website on the host: the document
// root, and the directory above it in the app directory. WordPress reads the first that exists.
func (d *Deps) wpConfigPaths(w *agentv1.Website) []string {
	app := d.Host.AppDir(w.GetUnixUser())
	root := filepath.Join(app, strings.TrimPrefix(documentRoot(w), "/app"))
	paths := []string{filepath.Join(root, "wp-config.php")}
	if root != app {
		paths = append(paths, filepath.Join(filepath.Dir(root), "wp-config.php"))
	}
	return paths
}

// errNoWPConfig is the error of readWPConfig when the website has no wp-config.php.
var errNoWPConfig = errors.New("no wp-config.php")

// readWPConfig reads wp-config.php of a website as the website user (CF-05). It gives the path
// on the host and the text.
func (d *Deps) readWPConfig(ctx context.Context, w *agentv1.Website) (string, string, error) {
	paths := d.wpConfigPaths(w)
	out, err := d.asUser(ctx, w.GetUnixUser(), "", append([]string{"sh", "-c", wpConfigScript, "sh"}, paths...)...)
	if err != nil {
		if strings.Contains(err.Error(), "exit status 3") {
			return "", "", fmt.Errorf("%w in %s", errNoWPConfig, documentRoot(w))
		}
		return "", "", commandError("read wp-config.php", err)
	}
	path, config, _ := strings.Cut(out, "\n")
	if !slices.Contains(paths, path) {
		return "", "", errors.New("the agent could not read wp-config.php")
	}
	return path, config, nil
}

// writeWPConfigScript replaces wp-config.php with the text on stdin. The text goes to a new
// file with the mode of the old file first, so that PHP never reads a part of the file.
const writeWPConfigScript = `f="$1" t="$1.cf-new"
[ -f "$f" ] && [ ! -L "$f" ] || exit 3
rm -f -- "$t" && cat >"$t" && chmod --reference="$f" -- "$t" && mv -f -- "$t" "$f"`

// writeWPConfig writes wp-config.php of a website as the website user. The text goes on
// stdin: it can have passwords.
func (d *Deps) writeWPConfig(ctx context.Context, unixUser, path, config string) error {
	if _, err := d.asUser(ctx, unixUser, config, "sh", "-c", writeWPConfigScript, "sh", path); err != nil {
		if strings.Contains(err.Error(), "exit status 3") {
			return fmt.Errorf("%s is not a file, or it is a symbolic link, so the agent does not change it", strings.TrimPrefix(path, d.Host.AppDir(unixUser)))
		}
		return commandError("write wp-config.php", err)
	}
	return nil
}

// objectCacheRemoveDropIn is the PHP code that removes the drop-in of Redis Object Cache. It
// leaves the drop-in of a different plugin.
const objectCacheRemoveDropIn = `$f = WP_CONTENT_DIR . "/object-cache.php";
if (!file_exists($f)) { echo "cf-drop-in:none"; }
elseif (strpos((string) file_get_contents($f, false, null, 0, 8192), "Plugin Name: Redis Object Cache Drop-In") === false) { echo "cf-drop-in:other"; }
elseif (unlink($f)) { echo "cf-drop-in:removed"; }
else { WP_CLI::error("PHP could not remove " . $f); }`

// objectCacheCheck is the PHP code that checks that WordPress uses the drop-in, and that the
// drop-in connects to Valkey.
const objectCacheCheck = `global $wp_object_cache;
if (wp_using_ext_object_cache() && is_object($wp_object_cache) && method_exists($wp_object_cache, "redis_status") && $wp_object_cache->redis_status()) { echo "cf-object-cache:ok"; }
else { echo "cf-object-cache:off ", implode("; ", is_object($wp_object_cache) && isset($wp_object_cache->errors) ? (array) $wp_object_cache->errors : array()); }`

// removeObjectCacheDropIn removes the drop-in of Redis Object Cache with no plugins loaded.
func (d *Deps) removeObjectCacheDropIn(ctx context.Context, site *Site) error {
	out, err := d.wp(ctx, site, "", append([]string{"eval", objectCacheRemoveDropIn}, wpMaintenance...)...)
	if err != nil {
		return fmt.Errorf("the agent could not remove the drop-in wp-content/object-cache.php: %s", strings.TrimPrefix(err.Error(), "wp eval "+objectCacheRemoveDropIn+": "))
	}
	if !strings.Contains(out, "cf-drop-in:") {
		return errors.New("the agent could not remove the drop-in wp-content/object-cache.php: WP-CLI gave no answer")
	}
	return nil
}

// checkObjectCache checks that WordPress loads with its plugins and its theme, and that the
// object cache connects to Valkey.
func (d *Deps) checkObjectCache(ctx context.Context, site *Site) error {
	if err := d.wpLoads(ctx, site); err != nil {
		return err
	}
	out, err := d.wp(ctx, site, "", append([]string{"eval", objectCacheCheck}, wpMaintenance...)...)
	if err != nil {
		return fmt.Errorf("the agent could not check the object cache: %s", strings.TrimPrefix(err.Error(), "wp eval "+objectCacheCheck+": "))
	}
	if strings.Contains(out, "cf-object-cache:ok") {
		return nil
	}
	_, reason, _ := strings.Cut(out, "cf-object-cache:off")
	if reason = wpText(strings.TrimSpace(reason), 300); reason == "" {
		reason = "WordPress does not use the drop-in wp-content/object-cache.php"
	}
	return fmt.Errorf("the object cache does not connect to Valkey: %s", reason)
}

// changeWPConfigObjectCache writes the block of the panel with these lines to wp-config.php of
// a website. No lines: the agent removes the block.
func (d *Deps) changeWPConfigObjectCache(ctx context.Context, w *agentv1.Website, lines []string) error {
	path, config, err := d.readWPConfig(ctx, w)
	if errors.Is(err, errNoWPConfig) && lines == nil {
		return nil
	}
	if err != nil {
		return err
	}
	changed := removeWPConfigObjectCache(config)
	if lines != nil {
		if changed, err = setWPConfigObjectCache(config, lines); err != nil {
			return err
		}
	}
	if changed == config {
		return nil
	}
	return d.writeWPConfig(ctx, w.GetUnixUser(), path, changed)
}

// checkObjectCacheRequest checks a request to turn the object cache on or off.
func (d *Deps) checkObjectCacheRequest(req *agentv1.SetWordPressObjectCacheRequest) error {
	user, name := req.GetUnixUser(), req.GetDatabase()
	errs := []error{validate.ID(req.GetWebsiteId()), validate.UnixUser(user)}
	if req.GetOn() || name != "" {
		errs = append(errs, validate.TenantDatabaseName(user, name), checkWebsiteServer(req.GetDatabaseServer(), "valkey"))
	}
	if req.GetOn() && validate.DatabasePassword(req.GetPassword()) != nil {
		errs = append(errs, errors.New("the password of the Valkey user must have 16 to 64 letters and digits"))
	}
	if err := errors.Join(errs...); err != nil {
		return err
	}
	return d.checkOwner(req.GetWebsiteId(), user)
}

// SetWordPressObjectCache turns the object cache of a WordPress site on or off.
func (d *Deps) SetWordPressObjectCache(req *agentv1.SetWordPressObjectCacheRequest) (jobs.Job, error) {
	if err := d.checkObjectCacheRequest(req); err != nil {
		return jobs.Job{}, err
	}
	if req.GetOn() {
		return d.objectCacheOn(req), nil
	}
	return d.objectCacheOff(req), nil
}

// objectCacheOn is the job that turns the object cache on. When a step fails, the agent undoes
// all steps: a step can fail after it changed the site.
func (d *Deps) objectCacheOn(req *agentv1.SetWordPressObjectCacheRequest) jobs.Job {
	var (
		number    int
		wasActive bool
		inv       *wpInventory
	)
	name, websiteID := req.GetDatabase(), req.GetWebsiteId()
	return jobs.Job{ID: req.GetJobId(), Key: websiteID, Long: true, Steps: []jobs.Step{
		{Name: "Create the Valkey database", Do: func(ctx context.Context) error {
			if _, err := d.wordpressSite(websiteID); err != nil {
				return err
			}
			srv, err := d.websiteServer(ctx, websiteID, req.GetDatabaseServer(), "valkey")
			if err != nil {
				return err
			}
			number, err = d.valkeyCreate(ctx, srv, name, req.GetUnixUser()+"_", req.GetPassword())
			return err
		}},
		{Name: "Connect WordPress to Valkey", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			lines := objectCacheLines(name, req.GetPassword(), req.GetDatabaseServer().GetPort(), number)
			return d.changeWPConfigObjectCache(ctx, site.Website, lines)
		}},
		{Name: "Turn on the object cache", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			if _, err := d.wp(ctx, site, "", append([]string{"plugin", "is-installed", objectCachePlugin}, wpMaintenance...)...); err != nil {
				if _, err := d.wp(ctx, site, "", "plugin", "install", objectCachePlugin); err != nil {
					return err
				}
			}
			_, err = d.wp(ctx, site, "", append([]string{"plugin", "is-active", objectCachePlugin}, wpMaintenance...)...)
			if wasActive = err == nil; !wasActive {
				if _, err := d.wp(ctx, site, "", "plugin", "activate", objectCachePlugin); err != nil {
					return err
				}
			}
			// The plugin connects to Valkey first. Then it copies its drop-in to
			// wp-content/object-cache.php. It refuses a drop-in of a different plugin.
			_, err = d.wp(ctx, site, "", "redis", "enable")
			return err
		}},
		{Name: "Check WordPress", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			if err := d.checkObjectCache(ctx, site); err != nil {
				return err
			}
			got, err := d.checkWordPress(ctx, site)
			if err != nil {
				return err
			}
			inv = &got
			return nil
		}},
	}, OnFailure: func(ctx context.Context) {
		ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), objectCacheUndoLimit)
		defer cancel()
		site, err := d.wordpressSite(websiteID)
		if err == nil {
			// The drop-in goes first: without the settings of the panel, it connects to
			// no Valkey and stops each page.
			_ = d.removeObjectCacheDropIn(ctx, site)
			if !wasActive {
				_, _ = d.wp(ctx, site, "", append([]string{"plugin", "deactivate", objectCachePlugin}, wpMaintenance...)...)
			}
			_ = d.changeWPConfigObjectCache(ctx, site.Website, nil)
		}
		if srv, err := d.serverFor(websiteID, req.GetDatabaseServer().GetCustomer(), req.GetDatabaseServer().GetId(), "valkey"); err == nil {
			_ = d.valkeyDelete(ctx, srv, name)
		}
		if site != nil {
			if got, err := d.checkWordPress(ctx, site); err == nil {
				inv = &got
			}
		}
	}, ResultOnFailure: true, Result: func() map[string]any {
		r := map[string]any{"number": number}
		if inv != nil {
			r["wordpress"] = inv.result()
		}
		return r
	}}
}

// objectCacheOff is the job that turns the object cache off. Each step does nothing when its
// part is not there, so the job can run again after a failure.
func (d *Deps) objectCacheOff(req *agentv1.SetWordPressObjectCacheRequest) jobs.Job {
	var inv *wpInventory
	name, websiteID := req.GetDatabase(), req.GetWebsiteId()
	return jobs.Job{ID: req.GetJobId(), Key: websiteID, Long: true, Steps: []jobs.Step{
		{Name: "Turn off the object cache", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			// The drop-in goes first, while the settings of the panel are in wp-config.php.
			if err := d.removeObjectCacheDropIn(ctx, site); err != nil {
				return err
			}
			if _, err := d.wp(ctx, site, "", append([]string{"plugin", "is-active", objectCachePlugin}, wpMaintenance...)...); err != nil {
				return nil
			}
			_, err = d.wp(ctx, site, "", append([]string{"plugin", "deactivate", objectCachePlugin}, wpMaintenance...)...)
			return err
		}},
		{Name: "Disconnect WordPress from Valkey", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			return d.changeWPConfigObjectCache(ctx, site.Website, nil)
		}},
		{Name: "Remove the Valkey database", Do: func(ctx context.Context) error {
			if name == "" {
				return nil
			}
			srv, err := d.serverFor(websiteID, req.GetDatabaseServer().GetCustomer(), req.GetDatabaseServer().GetId(), "valkey")
			if err != nil {
				return err
			}
			return d.valkeyDelete(ctx, srv, name)
		}},
		{Name: "Check WordPress", Do: func(ctx context.Context) error {
			site, err := d.wordpressSite(websiteID)
			if err != nil {
				return err
			}
			if err := d.wpLoads(ctx, site); err != nil {
				return err
			}
			got, err := d.checkWordPress(ctx, site)
			if err != nil {
				return err
			}
			inv = &got
			return nil
		}},
	}, ResultOnFailure: true, Result: func() map[string]any {
		if inv == nil {
			return map[string]any{}
		}
		return map[string]any{"wordpress": inv.result()}
	}}
}
