package main

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// "cf plans features" lists the switches and the limits that a plan can set.
func TestPlansFeaturesListsTheSwitches(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		if r.URL.Path != "/api/v1/plan-features" {
			http.NotFound(w, r)
			return
		}
		w.Write([]byte(`{"data":[{"key":"staging","kind":"switch","label":"Staging copies","description":"A copy.","default":true},{"key":"terminal","kind":"switch","label":"Web terminal and commands","description":"A shell.","default":true}]}`))
	}))
	defer srv.Close()
	a, out := testApp(srv)

	if err := a.dispatch(context.Background(), []string{"plans", "features"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 3 || row(lines[0]) != "KEY KIND LABEL DEFAULT" || !strings.HasPrefix(row(lines[1]), "staging switch Staging copies") || !strings.HasPrefix(row(lines[2]), "terminal switch Web terminal and commands") {
		t.Errorf("output:\n%s", out)
	}
	if err := a.dispatch(context.Background(), []string{"plans", "remove"}); err == nil {
		t.Error("an unknown command was accepted")
	}
}
