import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";
import { App } from "../App";
import type { ChannelList } from "../api/notificationChannels";
import type { NotificationDelivery } from "../api/notifications";
import { getState } from "../api/store";
import type { Role } from "../api/types";
import { reset, signedIn, type PanelApi } from "../test/panelApi";

afterEach(() => {
  cleanup();
  reset();
});

async function open(role: Role, before?: (api: PanelApi) => void): Promise<PanelApi> {
  const api = await signedIn(role);
  before?.(api);
  render(<MemoryRouter initialEntries={["/settings/notifications"]}><App /></MemoryRouter>);
  return api;
}

const card = async () => (await screen.findByRole("heading", { name: "Chat and webhooks" })).closest(".card") as HTMLElement;

const saved = (over: Record<string, unknown>) => ({
  id: "01m7cqzs80k09pgk0000000099", scope: "personal", type: "slack", name: "New", events: ["job.failed"], enabled: true,
  target: "hooks.slack.com/…/abcd", lastError: null, lastSentAt: null, createdAt: "2026-11-29T10:00:00+00:00", canEdit: true, ...over,
});

describe("the chat and webhook channels", () => {
  it("lists the channels of the user and of the account", async () => {
    await open("owner");
    const channels = await card();
    const slack = (await within(channels).findByText("#acme-alerts")).closest("tr")!;
    expect(slack.textContent).toContain("Slack");
    expect(slack.textContent).toContain("hooks.slack.com/…/3Zt1");
    expect(slack.textContent).toContain("Only me");
    expect(slack.textContent).toContain("6 events");
    expect(within(slack).getByText("On")).toBeTruthy();
    const telegram = within(channels).getByText("Acme on-call").closest("tr")!;
    expect(telegram.textContent).toContain("Account");
    expect(telegram.textContent).toContain("chat -100223…66");
  });

  it("shows the last error of a panel channel to an administrator", async () => {
    await open("administrator");
    const channels = await card();
    const discord = (await within(channels).findByText("Operations")).closest("tr")!;
    expect(discord.textContent).toContain("Panel");
    expect(discord.textContent).toContain("Discord answered with HTTP status 404.");
    const webhook = within(channels).getByText("Incident tool").closest("tr")!;
    expect(within(webhook).getByText("Off")).toBeTruthy();
    expect(webhook.textContent).toContain("Not sent yet");
  });

  it("adds a Slack channel with the selected events", async () => {
    const api = await open("owner");
    api.on("POST /notification-channels", (body) => [201, saved(body as Record<string, unknown>)]);
    fireEvent.click(within(await card()).getByRole("button", { name: "Add channel" }));
    const dialog = screen.getByRole("dialog");
    // Slack is the first type. The help names where to get the URL.
    expect((within(dialog).getByRole("radio", { name: "Slack" }) as HTMLInputElement).checked).toBe(true);
    expect(dialog.textContent).toContain("copy the webhook URL");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "#ops" } });
    fireEvent.change(within(dialog).getByLabelText("Webhook URL"), { target: { value: " https://hooks.slack.com/services/T0/B0/x " } });
    // All the events are selected first. Clear them, then select two.
    const all = within(dialog).getByRole("checkbox", { name: "Select all" }) as HTMLInputElement;
    expect(all.checked).toBe(true);
    fireEvent.click(all);
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Websites that are down/ }));
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Failed jobs/ }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Add channel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    // The events go in the order of the list.
    expect(api.changes.at(-1)).toEqual({
      method: "POST", path: "/notification-channels",
      body: { scope: "personal", type: "slack", name: "#ops", events: ["job.failed", "uptime.down"], url: "https://hooks.slack.com/services/T0/B0/x" },
    });
  });

  it("shows the signing secret of a new webhook one time", async () => {
    const api = await open("administrator");
    api.on("POST /notification-channels", (body) => [201, { ...saved({ ...(body as object), scope: "panel", type: "webhook" }), secret: "s3cr3t-value" }]);
    fireEvent.click(within(await card()).getByRole("button", { name: "Add channel" }));
    const dialog = screen.getByRole("dialog");
    fireEvent.click(within(dialog).getByRole("radio", { name: "Webhook" }));
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "Pager" } });
    fireEvent.change(within(dialog).getByLabelText("Who gets it"), { target: { value: "panel" } });
    fireEvent.change(within(dialog).getByLabelText("Webhook URL"), { target: { value: "https://hooks.example.net/in" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Add channel" }));
    const secret = await screen.findByRole("dialog", { name: "Copy the signing secret" });
    expect(within(secret).getByLabelText("Signing secret").textContent).toBe("s3cr3t-value");
    expect(secret.textContent).toContain("one time only");
    expect(api.changes.at(-1)?.body).toMatchObject({ scope: "panel", type: "webhook", name: "Pager", url: "https://hooks.example.net/in" });
    fireEvent.click(within(secret).getByRole("button", { name: "I copied the secret" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("sends a test message and shows the reason of a failure", async () => {
    const api = await open("administrator");
    const channels = await card();
    api.on("POST /notification-channels/*/test", () => ({ ok: true }));
    fireEvent.click(await within(channels).findByRole("button", { name: "Actions for Operations" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Send test message" }));
    expect(await within(channels).findByText(/Operations accepted the test message\./)).toBeTruthy();
    expect(api.changes.at(-1)).toEqual({ method: "POST", path: "/notification-channels/01m7cqzs80k09pgk0000000004/test", body: undefined });

    api.on("POST /notification-channels/*/test", () => [422, { ok: false, message: "Discord answered with HTTP status 404. The answer is \"Unknown Webhook\"." }]);
    fireEvent.click(within(channels).getByRole("button", { name: "Actions for Operations" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Send test message" }));
    const alert = await within(channels).findByRole("alert");
    expect(alert.textContent).toContain("The test message to Operations failed.");
    expect(alert.textContent).toContain("Unknown Webhook");
  });

  it("turns off a channel and removes one after a confirmation", async () => {
    const api = await open("owner");
    const channels = await card();
    api.on("PATCH /notification-channels/*", (body) => saved({ name: "#acme-alerts", ...(body as object) }));
    fireEvent.click(await within(channels).findByRole("button", { name: "Actions for #acme-alerts" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Turn off" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "PATCH", path: "/notification-channels/01m7cqzs80k09pgk0000000001", body: { enabled: false } }));
    expect(await within(within(channels).getByText("#acme-alerts").closest("tr")!).findByText("Off")).toBeTruthy();

    api.on("DELETE /notification-channels/*", () => [204, null]);
    fireEvent.click(within(channels).getByRole("button", { name: "Actions for Acme on-call" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Remove" }));
    const dialog = screen.getByRole("dialog", { name: "Remove the channel?" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Remove channel" }));
    await waitFor(() => expect(api.changes.at(-1)).toEqual({ method: "DELETE", path: "/notification-channels/01m7cqzs80k09pgk0000000002", body: undefined }));
  });

  it("keeps the saved token of a Telegram channel when the field is empty", async () => {
    const api = await open("owner");
    api.on("PATCH /notification-channels/*", (body) => saved({ type: "telegram", ...(body as object) }));
    fireEvent.click(await within(await card()).findByRole("button", { name: "Actions for Acme on-call" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).queryByRole("radio")).toBeNull();
    fireEvent.change(within(dialog).getByLabelText("Chat ID"), { target: { value: "@acme_alerts" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(api.changes.at(-1)).toEqual({
      method: "PATCH", path: "/notification-channels/01m7cqzs80k09pgk0000000002",
      body: { name: "Acme on-call", events: ["uptime.down", "uptime.up", "malware.found"], chatId: "@acme_alerts" },
    });
  });

  it("shows the channels with no actions to a user who cannot change them", async () => {
    await open("owner", (api) => api.change<ChannelList>("/notification-channels", (list) => {
      list.scopes = [];
      for (const c of list.data) c.canEdit = false;
    }));
    const channels = await card();
    expect(await within(channels).findByText("#acme-alerts")).toBeTruthy();
    expect(within(channels).queryByRole("button", { name: "Add channel" })).toBeNull();
    expect(within(channels).queryByRole("button", { name: /^Actions for/ })).toBeNull();
  });

  it("does not show the channels to a member with a list of websites", async () => {
    // EnsureWebsiteList refuses the request.
    await open("owner", () => { getState().session.user.limitedWebsites = true; });
    expect(await screen.findByRole("switch", { name: "Email for Failed jobs" })).toBeTruthy();
    expect(screen.queryByRole("heading", { name: "Chat and webhooks" })).toBeNull();
  });

  it("shows the channel of a sent message, with no button to send it again", async () => {
    await open("administrator", (api) => api.change<{ data: NotificationDelivery[] }>("/notifications?perPage=50", (list) => {
      list.data[0] = { ...list.data[0], state: "failed", channel: { id: "01m7cqzs80k09pgk0000000004", type: "discord", name: "Operations" }, recipient: "Operations" };
    }));
    const sent = (await screen.findByRole("heading", { name: "Sent emails" })).closest(".card") as HTMLElement;
    const row = (await within(sent).findByText("Operations")).closest("tr")!;
    expect(row.textContent).toContain("Discord");
    expect(row.textContent).toContain("Failed");
    expect(within(row).queryByRole("button", { name: "Send again" })).toBeNull();
    expect(within(sent).getAllByText("Email").length).toBeGreaterThan(0);
  });
});
