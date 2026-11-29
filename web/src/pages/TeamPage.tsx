import { useState } from "react";
import { useAction, useLoad, useStore } from "../api/hooks";
import type { NewAccess } from "../api/store";
import { addMember, changeMember, listTeam, removeMember, type TeamMember, type TeamRoleOption } from "../api/team";
import type { TeamRole } from "../api/types";
import { ConfirmIdentityFields, NO_CONFIRMATION } from "../components/ConfirmIdentity";
import { Topbar } from "../components/Layout";
import { Card, Field, FormError, Modal, PageHeader, RowMenu, Status, TableWrap } from "../components/ui";
import { shortDate } from "../lib/format";
import { TEAM_ROLE_LABEL } from "../lib/roles";
import { AccessDialog } from "./CustomersPage";

/**
 * The team of the own account: the other administrators of the provider, or the other users of
 * the same reseller or website owner. A manager adds members and gives each member a team role
 * (docs/security.md#team-roles).
 */
export function TeamPage() {
  const state = useStore();
  const me = state.session.user;
  const administrator = me.role === "administrator";
  const team = useLoad(listTeam, []);
  const [adding, setAdding] = useState(false);
  const [changing, setChanging] = useState<TeamMember | null>(null);
  const [removing, setRemoving] = useState<TeamMember | null>(null);
  const [access, setAccess] = useState<NewAccess | null>(null);
  const members = team.data?.members ?? [];
  const roles = team.data?.roles ?? [];
  const manager = me.scopes.includes("team:write");

  return (
    <>
      <Topbar />
      <main id="main" className="content">
        <PageHeader
          title="Team"
          description={administrator
            ? "The administrators of the panel. The team role of each administrator gives what the administrator can see and change."
            : "The users of your account. The team role of each user gives what the user can see and change."}
          actions={manager && <button type="button" className="btn btn-primary" onClick={() => setAdding(true)}>Add member</button>}
        />
        <FormError error={team.error} />
        <div className="stack">
          <Card title="Members">
            <TableWrap>
              <table aria-busy={team.loading}>
                <thead><tr><th scope="col">Member</th><th scope="col">Team role</th><th scope="col">Sign-in</th><th scope="col">Since</th><th scope="col"><span className="visually-hidden">Actions</span></th></tr></thead>
                <tbody>
                  {members.map((m) => (
                    <tr key={m.id}>
                      <td><strong>{m.name}</strong><span className="cell-sub">{m.email}</span></td>
                      <td>{TEAM_ROLE_LABEL[m.teamRole]}</td>
                      <td>
                        {m.mustChangePassword ? <Status tone="warning">Temporary password</Status> : m.totpEnabled ? <Status tone="success">Password and TOTP</Status> : <Status tone="neutral">Password only</Status>}
                      </td>
                      <td>{m.createdAt ? shortDate(m.createdAt) : ""}</td>
                      <td className="cell-actions">
                        {m.id === me.id ? <span className="muted small nowrap">You</span> : manager && (
                          <RowMenu label={`Actions for ${m.email}`} actions={[
                            { label: "Change team role…", onSelect: () => setChanging(m) },
                            { label: "Remove from the team…", onSelect: () => setRemoving(m), danger: true },
                          ]} />
                        )}
                      </td>
                    </tr>
                  ))}
                  {members.length === 0 && <tr><td colSpan={5} className="muted">{team.loading ? "Loading…" : "No members."}</td></tr>}
                </tbody>
              </table>
            </TableWrap>
          </Card>
          {roles.length > 0 && (
            <Card title="Team roles">
              <TableWrap>
                <table>
                  <thead><tr><th scope="col">Role</th><th scope="col">What the member can do</th></tr></thead>
                  <tbody>
                    {roles.map((r) => (
                      <tr key={r.value}>
                        <th scope="row" className="nowrap">{r.label}</th>
                        <td>{r.description}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </TableWrap>
            </Card>
          )}
        </div>
        {adding && <AddDialog roles={roles} administrator={administrator} onClose={() => setAdding(false)} onDone={(a) => { setAdding(false); setAccess(a); team.reload(); }} />}
        {changing && <ChangeDialog member={changing} roles={roles} administrator={administrator} onClose={() => setChanging(null)} onDone={() => { setChanging(null); team.reload(); }} />}
        {removing && <RemoveDialog member={removing} administrator={administrator} onClose={() => setRemoving(null)} onDone={() => { setRemoving(null); team.reload(); }} />}
        {access && <AccessDialog access={access} onClose={() => setAccess(null)} />}
      </main>
    </>
  );
}

function RoleField({ roles, value, onChange, error }: { roles: TeamRoleOption[]; value: TeamRole; onChange: (role: TeamRole) => void; error?: string }) {
  const chosen = roles.find((r) => r.value === value);
  return (
    <Field label="Team role" hint={chosen?.description} error={error}>
      {(p) => (
        <select {...p} className="select" value={value} onChange={(e) => onChange(e.target.value as TeamRole)}>
          {roles.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
        </select>
      )}
    </Field>
  );
}

function AddDialog({ roles, administrator, onClose, onDone }: { roles: TeamRoleOption[]; administrator: boolean; onClose: () => void; onDone: (access: NewAccess) => void }) {
  const [form, setForm] = useState({ name: "", email: "", teamRole: (roles.find((r) => r.value === "viewer") ?? roles[0])?.value ?? "viewer" });
  // Second audit, finding F09: a new administrator needs the password and a code.
  const [confirm, setConfirm] = useState(NO_CONFIRMATION);
  const add = useAction(addMember);
  return (
    <Modal title="Add member" onClose={onClose} footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="add-member" className="btn btn-primary" disabled={add.busy}>Add member</button></>}>
      <form id="add-member" noValidate onSubmit={async (e) => {
        e.preventDefault();
        const r = await add.run(form, administrator ? confirm : undefined);
        if (r.ok) onDone(r.value);
      }}>
        <FormError error={add.error} shown={["name", "email", "teamRole", "password", "totp"]} />
        <p className="muted">The panel sends no email. The new member gets a temporary password, which you give to the member. The member must set a new password at the first sign-in.</p>
        <Field label="Name" error={add.error?.fields.name}>{(p) => <input {...p} className="input" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />}</Field>
        <Field label="Email" hint="The member signs in with this address." error={add.error?.fields.email}>{(p) => <input {...p} className="input" type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} />}</Field>
        <RoleField roles={roles} value={form.teamRole} onChange={(teamRole) => setForm({ ...form, teamRole })} error={add.error?.fields.teamRole} />
        {administrator && <ConfirmIdentityFields value={confirm} onChange={setConfirm} error={add.error} />}
      </form>
    </Modal>
  );
}

function ChangeDialog({ member, roles, administrator, onClose, onDone }: { member: TeamMember; roles: TeamRoleOption[]; administrator: boolean; onClose: () => void; onDone: () => void }) {
  const [role, setRole] = useState<TeamRole>(member.teamRole);
  const [confirm, setConfirm] = useState(NO_CONFIRMATION);
  const change = useAction(changeMember);
  return (
    <Modal title={`Change the team role of ${member.name}`} onClose={onClose} footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="change-member" className="btn btn-primary" disabled={change.busy || role === member.teamRole}>Change team role</button></>}>
      <form id="change-member" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if ((await change.run(member.id, role, administrator ? confirm : undefined)).ok) onDone();
      }}>
        <FormError error={change.error} shown={["teamRole", "password", "totp"]} />
        <RoleField roles={roles} value={role} onChange={setRole} error={change.error?.fields.teamRole} />
        <p className="muted small">The panel signs {member.name} out and deletes the API tokens of the member. The tokens had the scopes of the old role.</p>
        {administrator && <ConfirmIdentityFields value={confirm} onChange={setConfirm} error={change.error} />}
      </form>
    </Modal>
  );
}

function RemoveDialog({ member, administrator, onClose, onDone }: { member: TeamMember; administrator: boolean; onClose: () => void; onDone: () => void }) {
  const [confirm, setConfirm] = useState(NO_CONFIRMATION);
  const remove = useAction(removeMember);
  return (
    <Modal title={`Remove ${member.email} from the team?`} onClose={onClose} footer={<><button type="button" className="btn" onClick={onClose}>Cancel</button><button type="submit" form="remove-member" className="btn btn-danger-solid" disabled={remove.busy}>Remove member</button></>}>
      <form id="remove-member" noValidate onSubmit={async (e) => {
        e.preventDefault();
        if ((await remove.run(member.id, administrator ? confirm : undefined)).ok) onDone();
      }}>
        <FormError error={remove.error} shown={["password", "totp"]} />
        <p>{member.name} can no longer sign in. The panel deletes the user, the sessions and the API tokens of the member.</p>
        {administrator && <ConfirmIdentityFields value={confirm} onChange={setConfirm} error={remove.error} />}
      </form>
    </Modal>
  );
}
