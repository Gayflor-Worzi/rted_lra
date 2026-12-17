import { useEffect, useState } from 'react'
import api, { errMsg, unwrap } from '../api'
import { ErrorBox, PageTitle, Spinner } from '../ui'
import StaffRosterTable from '../components/StaffRosterTable'

/**
 * Neutral, read-only Team Leads & Officers roster. Account, Valuation and
 * Enforcement managers reach this page directly from their own workspace; the
 * backend scopes which staff they may see.
 */
export default function StaffRoster() {
  const [data, setData] = useState(null)
  const [error, setError] = useState('')
  const [search, setSearch] = useState('')

  useEffect(() => {
    api.get('/roster')
      .then((response) => setData(unwrap(response).data))
      .catch((exception) => setError(errMsg(exception, 'Could not load the staff roster.')))
  }, [])

  if (!data && !error) return <Spinner label="Loading staff roster…" />

  return (
    <div className="space-y-4">
      <PageTitle sub="Staff directory
      .">
        Staff Roster
      </PageTitle>
      {error
        ? <ErrorBox error={{ message: error }} />
        : <StaffRosterTable data={data} search={search} setSearch={setSearch} />}
    </div>
  )
}
