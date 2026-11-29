package actions

import (
	"errors"
	"strings"
	"testing"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/execx"
)

// The tools of a WordPress site (wordpress_tools.go).

func configureRequest(steps ...*agentv1.WpCliStep) *agentv1.ConfigureWordPressRequest {
	return &agentv1.ConfigureWordPressRequest{JobId: jobID2, WebsiteId: websiteID, Steps: steps}
}

func wpStep(args ...string) *agentv1.WpCliStep { return &agentv1.WpCliStep{Args: args} }

// wpToolRules are the answers of WP-CLI for the users and the debug mode of the site.
func wpToolRules() []execx.Rule {
	return []execx.Rule{
		{Prefix: wpCmd + "user list", Output: "PHP Notice: x\n" + `[{"ID":1,"user_login":"owner","user_email":"owner@acme.example","display_name":"Owner","roles":"administrator"},{"ID":"7","user_login":"editor","user_email":"ed@acme.example","display_name":"Ed","roles":"editor,shop_manager"},{"ID":"x","user_login":"bad"}]`},
		{Prefix: wpCmd + "config get WP_DEBUG --format=json", Output: "true\n"},
	}
}

func withWordPressTools(t *testing.T) (*Deps, *execx.Fake) {
	t.Helper()
	d, f := withWordPress(t)
	f.Rules = append(wpToolRules(), f.Rules...)
	return d, f
}

func TestConfigureWordPressRunsTheCommandsAndReadsTheSiteAgain(t *testing.T) {
	d, f := withWordPressTools(t)
	req := configureRequest(
		wpStep("plugin", "install", "query-monitor", "--activate"),
		&agentv1.WpCliStep{Args: []string{"user", "update", "7", "--prompt=user_pass"}, Stdin: "Newpassword1234567890\n"},
	)
	job, err := d.ConfigureWordPress(req)
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, s := range job.Steps {
		names = append(names, s.Name)
	}
	if got := strings.Join(names, "|"); got != "Change WordPress|Check WordPress" || !job.Long {
		t.Errorf("steps = %s, long = %v", got, job.Long)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	if !f.Called(wpCmd + "plugin install query-monitor --activate") {
		t.Errorf("no install: %v", f.Calls)
	}
	// The password goes on stdin, not in the arguments.
	if call, in := called(f, wpInput+"user update 7 --prompt=user_pass"); call == "" || in != "Newpassword1234567890\n" {
		t.Errorf("call %q, stdin %q", call, in)
	}
	for _, c := range f.Calls {
		if strings.Contains(c, "Newpassword") {
			t.Fatalf("the password is in the arguments: %s", c)
		}
	}
	if f.Called(asSite + "sh -c d=\"$1/wp-content\"") {
		t.Error("the agent wrote the plugin of the sign-in links with no request for it")
	}
	r := job.Result()
	if out := r["output"].(string); !strings.Contains(out, "$ wp plugin install\n") || !strings.Contains(out, "$ wp user update") || strings.Contains(out, "Newpassword") {
		t.Errorf("output = %q", out)
	}
	wp := r["wordpress"].(map[string]any)
	users := wp["users"].([]any)
	if len(users) != 2 || wp["debug"] != true {
		t.Fatalf("users = %v, debug = %v", users, wp["debug"])
	}
	ed := users[1].(map[string]any)
	if ed["id"] != float64(7) || ed["login"] != "editor" || len(ed["roles"].([]any)) != 2 {
		t.Errorf("user = %v", ed)
	}
	if call, _ := called(f, wpCmd+"user list"); !strings.Contains(call, "--number=500 --orderby=ID --order=ASC --fields=ID,user_login,user_email,display_name,roles --format=json --skip-plugins --skip-themes") {
		t.Errorf("user list = %q", call)
	}
}

func TestConfigureWordPressWritesThePluginOfTheSignInLinks(t *testing.T) {
	d, f := withWordPressTools(t)
	req := configureRequest(&agentv1.WpCliStep{Args: []string{"option", "update", "cloudfactory_sign_in", "--format=json", "--autoload=no"}, Stdin: `{"hash":"ab","user":1,"expires":1}`})
	req.SignInPlugin, req.NoCheck = true, true
	job, err := d.ConfigureWordPress(req)
	if err != nil {
		t.Fatal(err)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	call, in := called(f, asSite+"sh -c d=\"$1/wp-content\"")
	if !strings.HasSuffix(call, " sh "+d.Host.AppDir("acme_x7k2")+"/public") || !strings.Contains(in, "Plugin Name: Cloudfactory sign-in links") || !strings.Contains(in, "'cloudfactory_sign_in'") {
		t.Errorf("call %q, plugin %q", call, in)
	}
	write := callIndex(f.Calls, asSite+"sh -c d=\"$1/wp-content\"")
	option := callIndex(f.Calls, wpInput+"option update cloudfactory_sign_in --format=json --autoload=no")
	if write < 0 || option < write {
		t.Errorf("write %d, option %d", write, option)
	}
	// A sign-in link does not change the inventory.
	if f.Called(wpCmd+"core version") || job.Result()["wordpress"] != nil {
		t.Errorf("the agent read the site: %v", job.Result())
	}
}

func TestConfigureWordPressNeedsWpContentForTheSignInPlugin(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: asSite + "sh -c d=\"$1/wp-content\"", Err: errors.New("runuser: exit status 3")}}, f.Rules...)
	req := configureRequest(wpStep("option", "update", "x", "y"))
	req.SignInPlugin = true
	err := run(t)(d.ConfigureWordPress(req))
	if err == nil || !strings.Contains(err.Error(), "no wp-content directory in /app/public") {
		t.Fatalf("err = %v", err)
	}
	if f.Called(wpCmd + "option update") {
		t.Error("the command ran with no plugin")
	}
}

// The default plugins of a plan are optional: a plugin that does not install does not stop the
// others.
func TestConfigureWordPressContinuesAfterAnOptionalCommand(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "plugin install missing-plugin", Err: errors.New("runuser: exit status 1: Warning: Couldn't find 'missing-plugin' in the WordPress.org plugin directory.")}}, f.Rules...)
	req := configureRequest(
		&agentv1.WpCliStep{Args: []string{"plugin", "install", "missing-plugin", "--activate"}, Optional: true},
		&agentv1.WpCliStep{Args: []string{"plugin", "install", "akismet", "--activate"}, Optional: true},
	)
	job, err := d.ConfigureWordPress(req)
	if err != nil {
		t.Fatal(err)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	if !f.Called(wpCmd + "plugin install akismet --activate") {
		t.Errorf("the second plugin did not install: %v", f.Calls)
	}
	failed := job.Result()["failed"].([]map[string]any)
	if len(failed) != 1 || failed[0]["subject"] != "missing-plugin" || failed[0]["command"] != "wp plugin install" || !strings.Contains(failed[0]["error"].(string), "Couldn't find") {
		t.Errorf("failed = %v", failed)
	}
}

func TestConfigureWordPressStopsAtACommandThatFails(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "plugin deactivate", Err: errors.New("runuser: exit status 1: Error: The 'x' plugin could not be found.")}}, f.Rules...)
	err := run(t)(d.ConfigureWordPress(configureRequest(wpStep("plugin", "deactivate", "x"), wpStep("plugin", "uninstall", "x"))))
	if err == nil || err.Error() != "wp plugin deactivate: Error: The 'x' plugin could not be found." {
		t.Fatalf("err = %v", err)
	}
	if f.Called(wpCmd + "plugin uninstall") {
		t.Error("the change continued")
	}
}

// A plugin that stops WordPress goes off again.
func TestConfigureWordPressUndoesAChangeWhenWordPressDoesNotLoad(t *testing.T) {
	d, f := withWordPressTools(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "eval", Err: errors.New("runuser: exit status 255: PHP Fatal error:  Uncaught Error: Call to undefined function x()")}}, f.Rules...)
	req := configureRequest(wpStep("plugin", "activate", "broken"))
	req.CheckLoads = true
	req.Undo = []*agentv1.WpCliStep{wpStep("plugin", "deactivate", "broken", "--skip-plugins", "--skip-themes")}
	err := run(t)(d.ConfigureWordPress(req))
	if err == nil || !strings.HasPrefix(err.Error(), "WordPress does not load: wp eval") || !strings.Contains(err.Error(), "PHP Fatal error") || !strings.HasSuffix(err.Error(), "; the agent undid the change") {
		t.Fatalf("err = %v", err)
	}
	activate := callIndex(f.Calls, wpCmd+"plugin activate broken")
	check := callIndex(f.Calls, wpCmd+"eval")
	undo := callIndex(f.Calls, wpCmd+"plugin deactivate broken --skip-plugins --skip-themes")
	if activate < 0 || check < activate || undo < check {
		t.Errorf("activate %d, check %d, undo %d", activate, check, undo)
	}
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "plugin deactivate", Err: errors.New("runuser: exit status 1: Error: x")}}, f.Rules...)
	if err := run(t)(d.ConfigureWordPress(req)); err == nil || !strings.Contains(err.Error(), "the agent could not undo the change: wp plugin deactivate: Error: x") {
		t.Errorf("err = %v", err)
	}
}

func TestConfigureWordPressRefusesBadInput(t *testing.T) {
	d, _ := withWordPressTools(t)
	many := make([]*agentv1.WpCliStep, 51)
	for i := range many {
		many[i] = wpStep("plugin", "list")
	}
	for name, req := range map[string]*agentv1.ConfigureWordPressRequest{
		"no command":         configureRequest(),
		"many commands":      configureRequest(many...),
		"control":            configureRequest(wpStep("eval", "a\nb")),
		"empty command":      configureRequest(wpStep()),
		"NUL on stdin":       configureRequest(&agentv1.WpCliStep{Args: []string{"option", "update", "x"}, Stdin: "a\x00b"}),
		"large stdin":        configureRequest(&agentv1.WpCliStep{Args: []string{"option", "update", "x"}, Stdin: strings.Repeat("a", 64<<10+1)}),
		"undo with no check": {JobId: jobID2, WebsiteId: websiteID, Steps: []*agentv1.WpCliStep{wpStep("plugin", "list")}, Undo: []*agentv1.WpCliStep{wpStep("plugin", "list")}},
		"bad website":        {JobId: jobID2, WebsiteId: "../x", Steps: []*agentv1.WpCliStep{wpStep("plugin", "list")}},
	} {
		if _, err := d.ConfigureWordPress(req); err == nil {
			t.Errorf("%s: the request was accepted", name)
		}
	}
}

func TestWordPressDebugMode(t *testing.T) {
	d, f := withWordPress(t)
	site, _ := d.wordpressSite(websiteID)
	for out, want := range map[string]string{"true\n": "true", "1": "true", "false\n": "false", `""`: "false", "": "nil", `"getenv('X')"`: "nil"} {
		f.Rules = append([]execx.Rule{{Prefix: wpCmd + "config get WP_DEBUG", Output: out}}, wpRules()...)
		got := "nil"
		if v := d.wpDebug(t.Context(), site); v != nil {
			got = map[bool]string{true: "true", false: "false"}[*v]
		}
		if got != want {
			t.Errorf("%q: debug = %s, want %s", out, got, want)
		}
	}
	// A wp-config.php with no WP_DEBUG has no debug mode.
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "config get WP_DEBUG", Err: errors.New("runuser: exit status 1: Error: The constant or variable 'WP_DEBUG' is not defined in the 'wp-config.php' file.")}}, wpRules()...)
	if v := d.wpDebug(t.Context(), site); v == nil || *v {
		t.Errorf("debug = %v", v)
	}
}

// A site where WP-CLI cannot list the users is still a WordPress site.
func TestCheckWordPressWithNoUserList(t *testing.T) {
	d, f := withWordPress(t)
	f.Rules = append([]execx.Rule{{Prefix: wpCmd + "user list", Err: errors.New("runuser: exit status 1: Error: x")}}, f.Rules...)
	job, err := d.CheckWordPress(&agentv1.CheckWordPressRequest{JobId: jobID2, WebsiteId: websiteID})
	if err != nil {
		t.Fatal(err)
	}
	if err := runSteps(t, job, nil); err != nil {
		t.Fatal(err)
	}
	wp := job.Result()["wordpress"].(map[string]any)
	if _, ok := wp["users"]; ok || wp["version"] != "6.8.1" {
		t.Errorf("result = %v", wp)
	}
}

// The plugin of the sign-in links has the option and the parameter that the panel uses
// (App\Services\WordPressTools).
func TestSignInPluginHasTheNamesOfThePanel(t *testing.T) {
	for _, want := range []string{"const OPTION = 'cloudfactory_sign_in';", "const PARAMETER = 'cloudfactory-sign-in';", "hash_equals(", "delete_option(self::OPTION)", "defined('ABSPATH') || exit;"} {
		if !strings.Contains(signInPlugin, want) {
			t.Errorf("the plugin does not have %s", want)
		}
	}
}
