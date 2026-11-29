package caddy

import (
	"encoding/json"
	"strings"
	"testing"
)

// The administration of WordPress opens only for the addresses of AdminAllow. The edge proxy
// refuses the other addresses after the block list and the allow list of the website, and the
// paths that the pages of the site use stay open.
func TestWordPressAdminAllowList(t *testing.T) {
	s := Site{WebsiteID: securedID, Port: 20001, Hosts: []string{"shop.example"}, Primary: "shop.example", Security: &Security{
		Block:      []string{"198.51.100.7/32"},
		AdminAllow: []string{"203.0.113.10", "2001:db8::/32"},
	}}
	routes := subroutes(t, SiteRoute(s, "169.254.77.1"))
	if len(routes) != 3 {
		t.Fatalf("routes = %v", routes)
	}
	b, _ := json.Marshal(routes[1])
	text := string(b)
	for _, want := range []string{
		`"path":["*/wp-admin","*/wp-admin/*","*/wp-login.php"]`,
		`"not":[{"path":["*/wp-admin/admin-ajax.php","*/wp-admin/admin-post.php"]},{"remote_ip":{"ranges":["203.0.113.10","2001:db8::/32"]}}]`,
		`"status_code":403`,
		`"terminal":true`,
	} {
		if !strings.Contains(text, want) {
			t.Errorf("the route does not have %s:\n%s", want, text)
		}
	}
	if b, _ := json.Marshal(routes[0]); !strings.Contains(string(b), "198.51.100.7/32") {
		t.Errorf("the block list is not first: %s", b)
	}
	if handlerOf(routes[2], 0)["handler"] != "reverse_proxy" {
		t.Errorf("the last route = %v", routes[2])
	}
}

// An allow list of the administration alone turns the protection on.
func TestWordPressAdminAllowListIsProtection(t *testing.T) {
	if !(&Security{AdminAllow: []string{"203.0.113.10"}}).active() {
		t.Error("the protection is not active")
	}
}
