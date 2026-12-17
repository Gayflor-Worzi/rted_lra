import { Badge, Input } from '../ui'

/**
 * Read-only Team Leads & Officers roster shared by the Enforcement organization
 * workspace and the neutral /staff/roster page. It never renders mutation
 * controls; section placement remains authoritative in users.section_id.
 */
export default function StaffRosterTable({ data, search, setSearch }) {
  const rows = (data.staff_roster || []).filter((person) => [
    person.full_name,
    person.staff_id,
    person.section,
    person.role,
    person.supervisor,
    person.current_team,
    person.team_lead,
  ].some((value) => String(value || '').toLocaleLowerCase().includes(search.trim().toLocaleLowerCase())))

  return (
    <section className="space-y-4">
      <header>
        <p className="text-xs font-bold uppercase tracking-wide text-brand-600">Read-only staff roster</p>
        <h2 className="mt-1 text-xl font-extrabold text-navy-800">Team Leads & Officers</h2>
        <p className="mt-1 text-sm text-slate-600">
          Showing staff currently assigned to your {data.roster_section}. 
        </p>
      </header>
      <Input
        aria-label="Search staff roster"
        placeholder="Search name, staff ID, role, supervisor or team"
        value={search}
        onChange={(event) => setSearch(event.target.value)}
      />
      <div className="overflow-x-auto rounded-2xl border border-slate-200 bg-white">
        <table className="w-full text-left text-sm">
          <thead className="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
            <tr>
              <th className="px-4 py-3">Staff member</th>
              <th className="px-4 py-3">Staff ID</th>
              <th className="px-4 py-3">Section</th>
              <th className="px-4 py-3">Role</th>
              <th className="px-4 py-3">Supervisor</th>
              <th className="px-4 py-3">Team / Team Lead</th>
              <th className="px-4 py-3">Status</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {rows.map((person) => (
              <tr key={person.id}>
                <td className="px-4 py-3 font-semibold text-slate-800">{person.full_name}</td>
                <td className="px-4 py-3 text-slate-600">{person.staff_id || '—'}</td>
                <td className="px-4 py-3 text-slate-600">{person.section}</td>
                <td className="px-4 py-3 text-slate-600">{person.role || '—'}</td>
                <td className="px-4 py-3 text-slate-600">{person.supervisor || '—'}</td>
                <td className="px-4 py-3 text-slate-600">
                  {person.current_team || '—'}{person.team_lead ? ` · Lead: ${person.team_lead}` : person.is_team_lead ? ' · Team Lead' : ''}
                </td>
                <td className="px-4 py-3"><Badge tone={person.is_active ? 'green' : 'slate'}>{person.is_active ? 'Active' : 'Inactive'}</Badge></td>
              </tr>
            ))}
            {rows.length === 0 && (
              <tr><td className="px-4 py-8 text-center text-slate-500" colSpan={7}>No staff match this search.</td></tr>
            )}
          </tbody>
        </table>
      </div>
      <p className="text-xs text-slate-500">This view cannot change staff sections, teams, memberships, or Team Leads.</p>
    </section>
  )
}
