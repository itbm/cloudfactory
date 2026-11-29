package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"strconv"
	"strings"
)

// team lists the members of the own account of the signed-in user and changes their team
// roles (docs/security.md#team-roles). A change to the administrators needs the password, and
// the TOTP code when TOTP is on.
func (a *app) team(ctx context.Context, sub string, args []string) error {
	fs := flag.NewFlagSet(sub, flag.ContinueOnError)
	fs.SetOutput(a.err)
	totp := fs.String("totp", "", "the code from your authenticator app, for a change to the administrators")
	switch sub {
	case "list", "ls":
		return a.simpleList(ctx, "/team", []string{"name", "email", "teamRole", "totpEnabled", "mustChangePassword", "id"})
	case "add":
		name := fs.String("name", "", "the name of the member")
		email := fs.String("email", "", "the email address. The member signs in with it.")
		role := fs.String("role", "", "the team role, for example support or viewer")
		if err := fs.Parse(args); err != nil {
			return err
		}
		if *name == "" || *email == "" || *role == "" {
			return errors.New("give --name, --email and --role")
		}
		body := map[string]any{"name": *name, "email": *email, "teamRole": *role}
		if err := a.confirmForTeam(ctx, body, *totp); err != nil {
			return err
		}
		var out map[string]any
		if err := a.api.Do(ctx, http.MethodPost, "/team", nil, body, &out); err != nil {
			return err
		}
		if a.json {
			return a.printJSON(out)
		}
		fmt.Fprintf(a.out, "Added %s to the team (%s, ID %s).\n", cell(out["email"]), cell(out["teamRole"]), cell(out["id"]))
		a.temporaryPassword(out)
		return nil
	case "set-role":
		if err := need(args, 2, "a member (an email address or an ID) and a team role"); err != nil {
			return err
		}
		if err := fs.Parse(args[2:]); err != nil {
			return err
		}
		id, err := a.memberRef(ctx, args[0])
		if err != nil {
			return err
		}
		body := map[string]any{"teamRole": args[1]}
		if err := a.confirmForTeam(ctx, body, *totp); err != nil {
			return err
		}
		if err := a.api.Do(ctx, http.MethodPatch, "/team/"+id, nil, body, nil); err != nil {
			return err
		}
		fmt.Fprintf(a.out, "The team role is %s. The panel signed the member out and deleted the API tokens of the member.\n", args[1])
		return nil
	case "remove", "rm":
		if err := need(args, 1, "a member (an email address or an ID)"); err != nil {
			return err
		}
		if err := fs.Parse(args[1:]); err != nil {
			return err
		}
		id, err := a.memberRef(ctx, args[0])
		if err != nil {
			return err
		}
		body := map[string]any{}
		if err := a.confirmForTeam(ctx, body, *totp); err != nil {
			return err
		}
		// A request with no values has no body.
		var send any
		if len(body) > 0 {
			send = body
		}
		if err := a.api.Do(ctx, http.MethodDelete, "/team/"+id, nil, send, nil); err != nil {
			return err
		}
		fmt.Fprintln(a.out, "The member is removed from the team.")
		return nil
	}
	return fmt.Errorf("unknown command team %s", sub)
}

// confirmForTeam adds the password and the TOTP code when the signed-in user is an
// administrator: the team is then the administrators of the panel (audit finding F09).
func (a *app) confirmForTeam(ctx context.Context, body map[string]any, totp string) error {
	var me struct {
		Role string `json:"role"`
	}
	if err := a.api.Do(ctx, http.MethodGet, "/me", nil, nil, &me); err != nil {
		return err
	}
	if me.Role != "administrator" {
		return nil
	}
	return a.confirm(body, totp)
}

// memberRef gives the ID of a member of the team from an ID or an email address.
func (a *app) memberRef(ctx context.Context, ref string) (string, error) {
	byEmail := strings.Contains(ref, "@")
	if !byEmail {
		if _, err := strconv.Atoi(ref); err != nil {
			return "", fmt.Errorf("%q is not an email address or the ID of a member", ref)
		}
		return ref, nil
	}
	var out struct {
		Data []struct {
			ID    int    `json:"id"`
			Email string `json:"email"`
		} `json:"data"`
	}
	if err := a.api.Do(ctx, http.MethodGet, "/team", nil, nil, &out); err != nil {
		return "", err
	}
	for _, m := range out.Data {
		if strings.EqualFold(m.Email, ref) {
			return strconv.Itoa(m.ID), nil
		}
	}
	return "", fmt.Errorf("there is no member %s in the team", ref)
}
