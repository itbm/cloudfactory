package main

import (
	"context"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// containerImagePanel answers like the panel API for the container images of one customer.
// It records each change as "METHOD path body".
func containerImagePanel(t *testing.T) (*httptest.Server, *[]string) {
	var calls []string
	const shop = `{"id":"I1","customerId":"C1","customerName":"Acme Ltd","name":"Shop API","reference":"ghcr.io/acme/shop","tag":"1.4","digest":"sha256:1111111111111111111111111111111111111111111111111111111111111111","containerPort":3000,"command":[],"registryUsername":"octocat","websites":2}`
	const newer = `{"id":"I1","customerId":"C1","customerName":"Acme Ltd","name":"Shop API","reference":"ghcr.io/acme/shop","tag":"1.4","digest":"sha256:2222222222222222222222222222222222222222222222222222222222222222","containerPort":3000,"command":[],"registryUsername":"octocat","websites":2}`
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		body, _ := io.ReadAll(r.Body)
		if r.Method != http.MethodGet {
			calls = append(calls, strings.TrimSpace(r.Method+" "+r.URL.Path+" "+string(body)))
		}
		path := strings.TrimPrefix(r.URL.Path, "/api/v1")
		switch {
		case path == "/container-images" && r.Method == http.MethodGet:
			w.Write([]byte(`{"data":[` + shop + `],"canAdd":true}`))
		case path == "/container-images" && r.Method == http.MethodPost:
			w.WriteHeader(http.StatusCreated)
			w.Write([]byte(shop))
		case path == "/container-images/I1" && r.Method == http.MethodPatch:
			if strings.Contains(string(body), `"tag"`) {
				w.WriteHeader(http.StatusAccepted)
				w.Write([]byte(`{"image":` + newer + `,"jobs":[{"id":"J1"},{"id":"J2"}]}`))
				return
			}
			w.Write([]byte(`{"image":` + shop + `,"jobs":[]}`))
		case path == "/container-images/I1" && r.Method == http.MethodDelete:
			w.WriteHeader(http.StatusConflict)
			w.Write([]byte(`{"message":"A website uses this image. Change the runtime of the website first."}`))
		default:
			t.Errorf("unexpected request %s %s", r.Method, r.URL.Path)
			w.WriteHeader(http.StatusNotFound)
			w.Write([]byte(`{"message":"Not found."}`))
		}
	}))
	return srv, &calls
}

func TestContainerImagesListAndGet(t *testing.T) {
	srv, _ := containerImagePanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()

	if err := a.dispatch(ctx, []string{"container-images", "list"}); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != 2 || row(lines[1]) != "Shop API ghcr.io/acme/shop:1.4 111111111111 3000 2 Acme Ltd I1" {
		t.Errorf("output:\n%s", out)
	}

	out.Reset()
	if err := a.dispatch(ctx, []string{"container-images", "get", "shop api"}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"Image:         ghcr.io/acme/shop:1.4\n", "Sign-in:       user octocat\n", "Command:       the command of the image\n"} {
		if !strings.Contains(out.String(), want) {
			t.Errorf("no %q in:\n%s", want, out)
		}
	}
}

func TestContainerImagesChanges(t *testing.T) {
	srv, calls := containerImagePanel(t)
	defer srv.Close()
	a, out := testApp(srv)
	ctx := context.Background()
	t.Setenv(registryPasswordEnv, "ghp_secret")

	for _, args := range [][]string{
		{"container-images", "add", "Shop API", "--image", "ghcr.io/acme/shop", "--tag", "1.4", "--port", "3000", "--arg", "node", "--arg", "server.js", "--user", "octocat"},
		{"container-images", "update", "Shop API"},
		{"container-images", "set", "I1", "--port", "8080", "--no-command"},
		{"container-images", "set", "I1", "--password"},
		{"container-images", "set", "I1", "--no-sign-in"},
	} {
		if err := a.dispatch(ctx, args); err != nil {
			t.Fatalf("%v: %v", args, err)
		}
	}
	want := []string{
		`POST /api/v1/container-images {"command":["node","server.js"],"containerPort":3000,"name":"Shop API","reference":"ghcr.io/acme/shop","registryPassword":"ghp_secret","registryUsername":"octocat","tag":"1.4"}`,
		`PATCH /api/v1/container-images/I1 {"tag":"1.4"}`,
		`PATCH /api/v1/container-images/I1 {"command":null,"containerPort":8080}`,
		`PATCH /api/v1/container-images/I1 {"registryPassword":"ghp_secret"}`,
		`PATCH /api/v1/container-images/I1 {"registryUsername":null}`,
	}
	if strings.Join(*calls, "\n") != strings.Join(want, "\n") {
		t.Errorf("calls:\n%s", strings.Join(*calls, "\n"))
	}
	if !strings.Contains(out.String(), "2 websites get the change now.") || !strings.Contains(out.String(), "Digest:        sha256:2222") {
		t.Errorf("output:\n%s", out)
	}

	// The API refuses to remove an image that a website uses. A change needs a flag.
	if err := a.dispatch(ctx, []string{"container-images", "remove", "I1"}); err == nil || !strings.Contains(err.Error(), "A website uses this image") {
		t.Errorf("error: %v", err)
	}
	if err := a.dispatch(ctx, []string{"container-images", "set", "I1"}); err == nil {
		t.Error("a change with no flag is not an error")
	}
	if err := a.dispatch(ctx, []string{"container-images", "add", "Shop"}); err == nil || !strings.Contains(err.Error(), "--image") {
		t.Errorf("error: %v", err)
	}
}
