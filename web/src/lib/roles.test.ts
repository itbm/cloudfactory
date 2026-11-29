import { describe, expect, it } from "vitest";
import type { Role } from "../api/types";
import { NAVIGATION, canOpen } from "./roles";

const ROLES: Role[] = ["administrator", "reseller", "owner"];

describe("canOpen", () => {
  it("lets each role open the pages of its own menu", () => {
    for (const role of ROLES) {
      for (const section of NAVIGATION[role]) {
        for (const item of section.items) {
          expect(canOpen(role, item.to), `${role} ${item.to}`).toBe(true);
        }
      }
    }
  });

  it("keeps the pages of the other consoles closed", () => {
    const open = (path: string) => ROLES.filter((role) => canOpen(role, path));
    expect(open("/overview")).toEqual(["administrator"]);
    expect(open("/servers/abc")).toEqual(["administrator"]);
    expect(open("/customers")).toEqual(["administrator", "reseller"]);
    expect(open("/plans")).toEqual(["administrator", "reseller"]);
    expect(open("/brand")).toEqual(["reseller"]);
    expect(open("/account")).toEqual(["reseller", "owner"]);
    expect(open("/websites/abc")).toEqual(ROLES);
    expect(open("/settings")).toEqual(ROLES);
    expect(open("/Servers")).toEqual(["administrator"]);
    expect(open("/%73ervers")).toEqual(["administrator"]);
  });
});
