// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import { forwarderHost } from "../api/logForwarders";
import { signIn } from "../api/store";
import { apiJob, EMAIL, panelApi, reset, signedIn, website, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

const SHOP = "shop.acme.example.com";
const main = () => screen.getByRole("main");
const card = () => within(main()).getByRole("heading", { name: "Forwarding", level: 2 }).closest("section")!;
/** The changes of the log forwarders, with no sign-in. */
const changes = (api: PanelApi) => api.changes.filter((c) => c.path.includes("/log-forwarders"));

function open(name = SHOP) {
  render(<MemoryRouter initialEntries={[`/websites/${website(name).id}/logs`]}><App /></MemoryRouter>);
}

async function rows() {
  await waitFor(() => expect(within(card()).getAllByRole("row").length).toBeGreaterThan(2));
  return within(card()).getAllByRole("row").slice(1);
}

function menu(name: string, item: string) {
  fireEvent.click(within(card()).getByRole("button", { name: `Actions for ${name}` }));
  fireEvent.click(screen.getByRole("menuitem", { name: item }));
}

describe("the log forwarders of a website", () => {
  it("shows the forwarders with their state from the agent", async () => {
    await signedIn("owner");
    open();
    const [loki, syslog] = await rows();
    expect(loki.textContent).toContain("Grafana Cloud");
    expect(loki.textContent).toContain("Grafana Loki · logs-prod-012.grafana.net");
    expect(loki.textContent).toContain("Requests, Output, Errors");
    expect(loki.textContent).toContain("18,240 sent · 12 dropped");
    expect(syslog.textContent).toContain("Syslog over TLS · logs5.papertrailapp.com:21234");
    expect(syslog.textContent).toContain("Errors");
    expect(within(card()).getByRole("button", { name: "Add forwarder" }).hasAttribute("disabled")).toBe(false);
  });

  it("adds an HTTP forwarder with a header, and shows the errors of the form", async () => {
    const api = await signedIn("owner");
    open();
    await rows();
    api.on("POST /websites/*/log-forwarders", () => [422, { message: "The address is not valid.", errors: { url: ["Enter an HTTPS address with no user name or password."] } }]);
    fireEvent.click(within(card()).getByRole("button", { name: "Add forwarder" }));
    const dialog = screen.getByRole("dialog", { name: "Add a log forwarder" });
    fireEvent.change(within(dialog).getByLabelText("Kind"), { target: { value: "http" } });
    expect(dialog.textContent).toContain("accepts one JSON object on each line");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: " Axiom " } });
    fireEvent.change(within(dialog).getByLabelText("Address"), { target: { value: "http://api.axiom.co/v1/datasets/web/ingest" } });
    fireEvent.change(within(dialog).getByLabelText("Header name"), { target: { value: "Authorization" } });
    fireEvent.change(within(dialog).getByLabelText("Header value"), { target: { value: "Bearer xaat-1" } });
    fireEvent.click(within(dialog).getByLabelText("Output"));
    fireEvent.click(within(dialog).getByRole("button", { name: "Add forwarder" }));
    await waitFor(() => expect(within(dialog).getByLabelText("Address").getAttribute("aria-invalid")).toBe("true"));
    expect(dialog.textContent).toContain("Enter an HTTPS address");
    expect(changes(api)[0].body).toEqual({
      kind: "http", name: "Axiom", url: "http://api.axiom.co/v1/datasets/web/ingest", sources: ["access", "error"], enabled: true,
      credentials: { headerName: "Authorization", headerValue: "Bearer xaat-1" },
    });

    api.on("POST /websites/*/log-forwarders", (body) => [202, { logForwarder: { id: "01new", ...(body as object) }, job: apiJob({ action: "SetLogForwarding" }) }]);
    fireEvent.change(within(dialog).getByLabelText("Address"), { target: { value: "https://api.axiom.co/v1/datasets/web/ingest" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add forwarder" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(changes(api)[1].body).toMatchObject({ url: "https://api.axiom.co/v1/datasets/web/ingest" });
  });

  it("changes a forwarder and keeps its credentials, turns it off, and removes it", async () => {
    const api = await signedIn("owner");
    open();
    await rows();
    api.on("PATCH /websites/*/log-forwarders/*", (body) => [202, { logForwarder: body, job: apiJob() }]);
    api.on("DELETE /websites/*/log-forwarders/*", () => [202, { job: apiJob() }]);

    menu("Grafana Cloud", "Edit");
    const dialog = screen.getByRole("dialog", { name: "Change the log forwarder" });
    expect((within(dialog).getByLabelText("Address") as HTMLInputElement).value).toBe("https://logs-prod-012.grafana.net/loki/api/v1/push");
    // The panel does not show the credentials. The fields show when the user changes them.
    expect(within(dialog).queryByLabelText("Password")).toBeNull();
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Loki" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(changes(api)).toHaveLength(1));
    expect(changes(api)[0]).toMatchObject({ method: "PATCH", body: { kind: "loki", name: "Loki", sources: ["access", "output", "error"], enabled: true } });
    expect(changes(api)[0].body).not.toHaveProperty("credentials");

    // A token replaces the user name and the password.
    menu("Grafana Cloud", "Edit");
    const again = screen.getByRole("dialog", { name: "Change the log forwarder" });
    fireEvent.click(within(again).getByLabelText(/Change the credentials/));
    fireEvent.change(within(again).getByLabelText("Authentication"), { target: { value: "token" } });
    fireEvent.change(within(again).getByLabelText("Token"), { target: { value: "glc_new" } });
    fireEvent.change(within(again).getByLabelText("Tenant"), { target: { value: "team-a" } });
    fireEvent.click(within(again).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(changes(api)).toHaveLength(2));
    expect(changes(api)[1].body).toMatchObject({ credentials: { token: "glc_new", tenant: "team-a" } });

    menu("Papertrail", "Turn off");
    await waitFor(() => expect(changes(api)).toHaveLength(3));
    expect(changes(api)[2].body).toEqual({ enabled: false });

    menu("Papertrail", "Remove");
    const confirm = screen.getByRole("dialog", { name: "Remove this log forwarder?" });
    expect(confirm.textContent).toContain("logs5.papertrailapp.com:21234");
    fireEvent.click(within(confirm).getByRole("button", { name: "Remove" }));
    await waitFor(() => expect(changes(api)).toHaveLength(4));
    expect(changes(api)[3].method).toBe("DELETE");
  });

  it("sends a test entry and shows the error of the destination", async () => {
    const api = await signedIn("owner");
    open();
    await rows();
    api.on("POST /websites/*/log-forwarders/*/test", () => ({ ok: true }));
    menu("Grafana Cloud", "Send test entry");
    await waitFor(() => expect(within(card()).getByRole("status").textContent).toContain("The destination of Grafana Cloud accepted the test entry."));
    api.on("POST /websites/*/log-forwarders/*/test", () => [422, { message: "The destination did not accept the test entry: status 401", errors: { url: ["The destination did not accept the test entry: status 401"] } }]);
    menu("Papertrail", "Send test entry");
    await waitFor(() => expect(within(card()).getByRole("status").textContent).toContain("status 401"));
    expect(changes(api).map((c) => c.path.endsWith("/test"))).toEqual([true, true]);
  });

  it("shows the limit of the plan", async () => {
    const api = panelApi("owner");
    await signIn(EMAIL.owner, "password");
    api.change<{ limit: number }>(`/websites/${website(SHOP).id}/log-forwarders`, (b) => { b.limit = 2; });
    open();
    await rows();
    expect(within(card()).getByRole("button", { name: "Add forwarder" }).hasAttribute("disabled")).toBe(true);
    expect(card().textContent).toContain("The plan of this website permits 2 log forwarders.");
  });

  it("offers forwarding on a website with no forwarders", async () => {
    await signedIn("owner");
    open("acme.example.com");
    await waitFor(() => expect(within(card()).getByText("No log forwarders")).toBeTruthy());
    fireEvent.click(within(card()).getByRole("button", { name: "Add forwarder" }));
    expect(screen.getByRole("dialog", { name: "Add a log forwarder" })).toBeTruthy();
  });

  it("shows the forwarders with no actions to a user who can only read", async () => {
    const api = panelApi("owner");
    api.change<{ scopes: string[] }>("/me", (me) => { me.scopes = me.scopes.filter((s) => s !== "websites:write"); });
    await signIn(EMAIL.owner, "password");
    open();
    await rows();
    expect(within(card()).queryByRole("button", { name: "Add forwarder" })).toBeNull();
    expect(within(card()).queryByRole("button", { name: /^Actions for/ })).toBeNull();
  });

  it("gives the host of an address", () => {
    expect(forwarderHost("syslog+tls://logs.example.com:6514")).toBe("logs.example.com:6514");
    expect(forwarderHost("https://[2001:db8::1]:3100/loki/api/v1/push")).toBe("[2001:db8::1]:3100");
    expect(forwarderHost("https://api.axiom.co/v1/datasets/web/ingest?x=1")).toBe("api.axiom.co");
  });
});
