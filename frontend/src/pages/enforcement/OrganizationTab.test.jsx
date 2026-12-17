// @vitest-environment jsdom

import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import OrganizationTab from './OrganizationTab'

const { mockApiGet, mockApiPost } = vi.hoisted(() => ({ mockApiGet: vi.fn(), mockApiPost: vi.fn() }))

vi.mock('../../api', () => ({
  default: { get: mockApiGet, post: mockApiPost },
  unwrap: (response) => response.data,
  errMsg: (error) => error.message,
}))

let root
let mount

beforeEach(() => {
  globalThis.IS_REACT_ACT_ENVIRONMENT = true
  mount = document.createElement('div')
  document.body.append(mount)
  root = createRoot(mount)
})

afterEach(async () => {
  await act(async () => root?.unmount())
  document.body.replaceChildren()
  mockApiGet.mockReset()
  mockApiPost.mockReset()
})

const clickButton = async (label) => {
  const button = Array.from(mount.querySelectorAll('button')).find((item) =>
    item.textContent.includes(label) || item.getAttribute('aria-label')?.includes(label))
  if (!button) throw new Error(`Could not find button: ${label}. Available buttons: ${Array.from(mount.querySelectorAll('button')).map((item) => item.textContent.trim()).join(' | ')}`)
  await act(async () => button.click())
}

const organizationFixture = (overrides = {}) => {
  const district = { id: 2, name: 'District One', region_id: 1, county_id: 4, county: 'Central County', county_mapping_status: 'verified', is_active: true, region: 'Region One', classification: 'Urban' }
  const county = { id: 4, name: 'Central County', region_id: 1, region: 'Region One', is_active: true, district_count: 1 }
  const team = {
    id: 7,
    name: 'Existing Team',
    region_id: 1,
    region: 'Region One',
    county_id: 4,
    county: 'Central County',
    county_review_status: 'county_verified',
    county_verified_county_id: 4,
    supervisor: 'Supervisor One',
    is_active: true,
    is_configured: true,
    districts: [district],
    officers: [{ membership_id: 70, officer_id: 9, officer: 'Officer One', is_team_lead: true }],
  }
  return {
    can_manage: true,
    can_recommend: false,
    can_review: false,
    is_system_administrator: false,
    can_administer_geography: true,
    can_assign_supervisor: true,
    regions: [{
      id: 1,
      name: 'Region One',
      code: 'REG-1',
      classification: 'Urban',
      is_active: true,
      supervisor_id: 5,
      supervisor_active: true,
      supervisor: 'Supervisor One',
      districts: [district],
      counties: [county],
      teams: [team],
    }],
    counties: [county],
    districts: [district],
    teams: [team],
    officers: [{ id: 9, full_name: 'Officer One', staff_id: 'STAFF-001', current_team_id: null }],
    supervisors: [{ id: 5, full_name: 'Supervisor One', is_active: true }],
    recommendations: [],
    ...overrides,
  }
}

const renderOrganization = async (organization) => {
  await act(async () => root.render(null))
  mockApiGet.mockResolvedValue({ data: { data: organization } })
  await act(async () => root.render(<OrganizationTab />))
  await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))
}

const clickWorkspaceAction = async (label) => {
  const button = mount.querySelector(`button[aria-label="${label}"]`)
  if (!button) throw new Error(`Could not find workspace action: ${label}`)
  await act(async () => button.click())
}

const setInputValue = async (input, value) => {
  const setValue = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set
  await act(async () => {
    setValue.call(input, value)
    input.dispatchEvent(new Event('input', { bubbles: true }))
  })
}

const setSelectValue = async (select, value) => {
  await act(async () => {
    select.value = value
    select.dispatchEvent(new Event('change', { bubbles: true }))
  })
}

describe('Enforcement organization tab', () => {
  it('keeps Add Tax Region visible beside the Regions workspace heading when regions exist', async () => {
    await renderOrganization(organizationFixture())
    await clickButton('Tax Regions')

    expect(mount.querySelector('button[aria-label="Add Tax Region"]')?.textContent).toContain('Add Tax Region')
    await clickWorkspaceAction('Add Tax Region')
    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Add tax region')
    expect(mount.textContent).toContain('Workspace · Tax Regions')
    expect(mount.textContent).toContain('Regions · Organization setup')
  })

  it('renders the read-only section staff roster without organization mutation controls', async () => {
    await renderOrganization({
      roster_only: true,
      roster_section: 'Account & Records',
      staff_roster: [{
        id: 21,
        full_name: 'Account Officer',
        staff_id: 'ACCT-021',
        section: 'Account & Records',
        role: 'Account & Records Officer',
        supervisor: 'Account Manager',
        current_team: null,
        team_lead: null,
        is_active: true,
      }],
    })

    expect(mount.textContent).toContain('Read-only staff roster')
    expect(mount.textContent).toContain('Account Officer')
    expect(mount.textContent).toContain('ACCT-021')
    expect(mount.textContent).toContain('Account & Records')
    expect(mount.textContent).toContain('Section assignments are managed in Staff')
    expect(mount.querySelector('button')).toBeNull()
    expect(mockApiPost).not.toHaveBeenCalled()
  })

  it('creates Counties under a selected Region without leaving the County workspace', async () => {
    await renderOrganization(organizationFixture())
    await clickButton('County Management')
    await clickWorkspaceAction('Add County')

    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Add County')
    const dialog = mount.querySelector('[role="dialog"]')
    const regionSelect = Array.from(dialog.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent.includes('Region One')))
    await setSelectValue(regionSelect, '1')
    await setInputValue(dialog.querySelector('input[placeholder="Enter a name"]'), 'North County')
    mockApiPost.mockResolvedValue({ data: { data: { status: 'pending' }, message: 'County request submitted.' } })
    await clickButton('Submit add county')

    expect(mockApiPost).toHaveBeenCalledWith('/enforcement/organization/recommendations', {
      change_type: 'create_county',
      region_id: 1,
      name: 'North County',
    })
    expect(mount.querySelector('[role="dialog"]')).toBeNull()
    expect(mount.textContent).toContain('Workspace · County Management')
  })

  it('keeps a popup open when the server rejects its submission', async () => {
    await renderOrganization(organizationFixture())
    await clickButton('Tax Regions')
    await clickWorkspaceAction('Add Tax Region')
    await setInputValue(mount.querySelector('input[placeholder="Enter a name"]'), 'Failed Region')
    await setInputValue(mount.querySelector('input[placeholder="e.g. CENTRAL-URBAN"]'), 'FAILED-REGION')
    mockApiPost.mockRejectedValue(new Error('The server could not save this region.'))

    await clickButton('Submit add tax region')

    expect(mount.querySelector('[role="dialog"]')).not.toBeNull()
    expect(mount.textContent).toContain('The server could not save this region.')
  })

  it('prevents duplicate popup submissions while the server request is in flight', async () => {
    await renderOrganization(organizationFixture())
    await clickButton('Tax Regions')
    await clickWorkspaceAction('Add Tax Region')
    await setInputValue(mount.querySelector('input[placeholder="Enter a name"]'), 'Single Submit Region')
    await setInputValue(mount.querySelector('input[placeholder="e.g. CENTRAL-URBAN"]'), 'SINGLE-SUBMIT')
    let resolveRequest
    mockApiPost.mockImplementation(() => new Promise((resolve) => { resolveRequest = resolve }))

    await act(async () => {
      const form = mount.querySelector('[role="dialog"] form')
      form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
      form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    })

    expect(mockApiPost).toHaveBeenCalledTimes(1)
    await act(async () => {
      resolveRequest({ data: { data: { status: 'approved' }, message: 'Region created.' } })
      await Promise.resolve()
    })
    expect(mount.querySelector('[role="dialog"]')).toBeNull()
  })

  it('keeps Add District and Assign Districts distinct when districts exist', async () => {
    const district = { id: 3, name: 'Unassigned District', region_id: null, is_active: true }
    await renderOrganization(organizationFixture({
      districts: [...organizationFixture().districts, district],
    }))
    await clickButton('District Assignment')

    expect(mount.querySelector('button[aria-label="Add District"]')?.textContent).toContain('Add District')
    expect(mount.querySelector('button[aria-label="Assign Districts"]')?.textContent).toContain('Assign Districts')

    await clickWorkspaceAction('Add District')
    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Add district')
    expect(mount.textContent).toContain('Workspace · District Assignment')
    await clickButton('Close dialog')

    await clickWorkspaceAction('Assign Districts')
    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Assign districts to region')
    expect(mount.textContent).toContain('Workspace · District Assignment')
  })

  it('submits District County mapping in its selected Region context', async () => {
    const base = organizationFixture()
    await renderOrganization({
      ...base,
      counties: [...base.counties, { id: 6, name: 'North County', region_id: 1, region: 'Region One', is_active: true }],
    })
    await clickButton('District Assignment')
    await clickButton('Map County')
    const dialog = mount.querySelector('[role="dialog"]')
    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Map District to County')

    const countySelect = Array.from(dialog.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent === 'North County'))
    await setSelectValue(countySelect, '6')
    await setInputValue(dialog.querySelector('input[placeholder="Explain the verification basis"]'), 'Verified administrative mapping')
    mockApiPost.mockResolvedValue({ data: { data: { status: 'pending' }, message: 'Mapping request submitted.' } })
    await clickButton('Submit map district to county')

    expect(mockApiPost).toHaveBeenCalledWith('/enforcement/organization/recommendations', {
      change_type: 'map_district_to_county',
      district_id: 2,
      county_id: 6,
      reason: 'Verified administrative mapping',
    })
    expect(mount.textContent).toContain('Workspace · District Assignment')
  })

  it('keeps Create Team visible when existing teams are present and opens the team workflow', async () => {
    await renderOrganization(organizationFixture())
    await clickButton('Enforcement Teams')

    expect(mount.querySelector('button[aria-label="Create Team"]')?.textContent).toContain('Create Team')
    expect(mount.querySelector('button[aria-label="Assign Districts to Team"]')).not.toBeNull()
    expect(mount.querySelector('button[aria-label="Completed Enforcement Teams"]')).not.toBeNull()
    await clickWorkspaceAction('Create Team')
    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Create team')
    expect(mount.textContent).toContain('Workspace · Enforcement Teams')
    expect(mount.textContent).toContain('Team Lead')
  })

  it('opens the existing County verification action for a Team ready for review', async () => {
    const organization = organizationFixture()
    const reviewTeam = { ...organization.teams[0], county_review_status: 'ready_for_review', county_verified_county_id: null }
    await renderOrganization({
      ...organization,
      teams: [reviewTeam],
      regions: organization.regions.map((region) => ({ ...region, teams: [reviewTeam] })),
    })
    await clickButton('Enforcement Teams')
    await clickButton('Review County')

    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Review Team County')
    expect(mount.textContent).toContain('County review required')
    expect(mount.textContent).toContain('Workspace · Enforcement Teams')
    expect(mount.textContent).toContain('Team Existing Team will be reviewed for Central County')
  })

  it('limits new Team district choices to the selected verified County', async () => {
    const base = organizationFixture()
    const otherDistrict = { id: 8, name: 'Other County District', region_id: 1, county_id: 6, county: 'North County', county_mapping_status: 'verified', is_active: true, region: 'Region One', classification: 'Urban' }
    await renderOrganization({
      ...base,
      counties: [...base.counties, { id: 6, name: 'North County', region_id: 1, region: 'Region One', is_active: true }],
      districts: [...base.districts, otherDistrict],
      regions: base.regions.map((region) => ({ ...region, districts: [...region.districts, otherDistrict] })),
    })
    await clickButton('Enforcement Teams')
    await clickWorkspaceAction('Create Team')

    const dialog = mount.querySelector('[role="dialog"]')
    const countySelect = Array.from(dialog.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent.includes('Central County')))
    await setSelectValue(countySelect, '4')
    const districtSelect = dialog.querySelector('select[multiple]')
    expect(Array.from(districtSelect.options).map((option) => option.textContent)).toEqual(['District One · Central County'])
    expect(Array.from(dialog.querySelectorAll('select')).find((select) => select.disabled)?.value).toBe('1')
  })

  it('opens the existing team configuration workflow with the selected region and district context', async () => {
    const base = organizationFixture()
    const destinationDistrict = { id: 3, name: 'District Two', region_id: 1, county_id: 4, county: 'Central County', county_mapping_status: 'verified', is_active: true, region: 'Region One', classification: 'Urban' }
    await renderOrganization({
      ...base,
      regions: base.regions.map((region) => ({ ...region, districts: [...region.districts, destinationDistrict] })),
      districts: [...base.districts, destinationDistrict],
    })
    await clickButton('Enforcement Teams')
    await clickWorkspaceAction('Assign Districts to Team')

    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Update team')
    expect(mount.textContent).toContain('Workspace · Enforcement Teams')
    expect(mount.textContent).toContain('All Team Districts must have approved County mappings and belong to this single County.')

    const dialog = mount.querySelector('[role="dialog"]')
    const teamSelect = Array.from(dialog.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent === 'Select a Team'))
    await act(async () => {
      teamSelect.value = '7'
      teamSelect.dispatchEvent(new Event('change', { bubbles: true }))
    })

    const updatedDialog = mount.querySelector('[role="dialog"]')
    const regionSelect = Array.from(updatedDialog.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent.includes('Region One')))
    const districtSelect = updatedDialog.querySelector('select[multiple]')
    expect(regionSelect.value).toBe('1')
    expect(Array.from(districtSelect.selectedOptions).map((option) => option.textContent)).toEqual(['District One · Central County'])
    expect(Array.from(districtSelect.options).map((option) => option.textContent)).toEqual(['District One · Central County', 'District Two · Central County'])
    expect(mount.textContent).toContain('This routine change is applied immediately and recorded.')
    await act(async () => {
      districtSelect.options[1].selected = true
      districtSelect.dispatchEvent(new Event('change', { bubbles: true }))
    })
    expect(mount.textContent).toContain('pending until an Assistant Commissioner approves it')
    expect(mount.textContent).toContain('Workspace · Enforcement Teams')
  })

  it('shows supervisor and officer assignment actions only when their workflow is available', async () => {
    await renderOrganization(organizationFixture())

    await clickButton('Regional Supervisors')
    expect(mount.querySelector('button[aria-label="Assign Supervisor"]')).not.toBeNull()
    await clickWorkspaceAction('Assign Supervisor')
    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Assign regional supervisor')
    expect(mount.textContent).toContain('Assistant Commissioner approves it')
    expect(mount.textContent).toContain('Workspace · Regional Supervisors')
    await clickButton('Close dialog')

    await clickButton('Team Leads & Officers')
    expect(mount.querySelector('button[aria-label="Completed Team Leads & Officers"]')).not.toBeNull()
    expect(mount.textContent).toContain('Approved team memberships')
    expect(mount.textContent).toContain('Pending organization changes are reviewed separately in Organization Overview.')
    expect(mount.textContent).toContain('Officer One')
    expect(mount.textContent).toContain('Team Lead')
    expect(mount.querySelector('button[aria-label="Assign Officer"]')).not.toBeNull()
    await clickWorkspaceAction('Assign Officer')
    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Assign officer')
    expect(mount.textContent).toContain('Workspace · Team Leads & Officers')
  })

  it('distinguishes current memberships from pending recommendations in the review workspace', async () => {
    const organization = organizationFixture({
      recommendations: [{
        id: 71,
        change_type: 'assign_officer',
        payload: { team_id: 7, officer_id: 9, primary_district_id: 2 },
        status: 'pending',
        submitted_by: 'Supervisor One',
        submitted_at: '2026-10-30T08:52:48.000Z',
      }],
    })
    await renderOrganization(organization)
    await clickButton('Team Leads & Officers')

    expect(mount.textContent).toContain('Approved team memberships')
    expect(mount.textContent).toContain('Officer One')
    expect(mount.textContent).toContain('Pending organization changes are reviewed separately in Organization Overview.')
    await clickButton('Organization Overview')

    expect(mount.textContent).toContain('Assign officer')
    expect(mount.textContent).toContain('pending')
    expect(mount.textContent).toContain('Supervisor One')
  })

  it('uses the same prerequisite state for summary shortcuts and guided stage navigation', async () => {
    const organization = organizationFixture({ teams: [] })
    await renderOrganization(organization)

    const summaryShortcut = Array.from(mount.querySelectorAll('button')).find((button) =>
      button.textContent.includes('Leads & officers'))
    const guidedStage = mount.querySelector('button[aria-label="Locked Team Leads & Officers"]')

    expect(summaryShortcut.disabled).toBe(true)
    expect(summaryShortcut.title).toBe('Create an Enforcement Team first')
    expect(guidedStage.disabled).toBe(true)
    expect(guidedStage.textContent).toContain('Create an Enforcement Team first')
  })

  it('provides seven stage-specific workspaces with a consistent route back to the overview', async () => {
    await renderOrganization(organizationFixture())

    for (const [label, heading] of [
      ['Tax Regions', 'Workspace · Tax Regions'],
      ['County Management', 'Workspace · County Management'],
      ['District Assignment', 'Workspace · District Assignment'],
      ['Regional Supervisors', 'Workspace · Regional Supervisors'],
      ['Enforcement Teams', 'Workspace · Enforcement Teams'],
      ['Team Leads & Officers', 'Workspace · Team Leads & Officers'],
    ]) {
      await clickButton(label)
      expect(mount.textContent).toContain(heading)
      expect(Array.from(mount.querySelectorAll('button')).some((button) => button.textContent.includes('Organization Overview'))).toBe(true)
      expect(mount.querySelector('input[placeholder]')).not.toBeNull()
    }

    await clickButton('Organization Overview')
    expect(mount.textContent).toContain('Workspace · Organization Overview')
    expect(mount.textContent).toContain('Organization hierarchy')
  })

  it('keeps search input independent for each workspace', async () => {
    await renderOrganization(organizationFixture())
    await clickButton('Tax Regions')
    const regionSearch = mount.querySelector('input[placeholder="Search tax regions"]')
    await setInputValue(regionSearch, 'Region One')

    await clickButton('District Assignment')
    const districtSearch = mount.querySelector('input[placeholder="Search district assignment"]')
    expect(districtSearch.value).toBe('')
    await setInputValue(districtSearch, 'District One')

    await clickButton('Tax Regions')
    expect(mount.querySelector('input[placeholder="Search tax regions"]').value).toBe('Region One')
  })

  it('searches memberships by officer name and staff ID and filters by team and primary district', async () => {
    const base = organizationFixture()
    const secondDistrict = { id: 3, name: 'District Two', region_id: 1, county_id: 4, county: 'Central County', county_mapping_status: 'verified', is_active: true, region: 'Region One', classification: 'Urban' }
    const team = {
      ...base.teams[0],
      districts: [...base.teams[0].districts, secondDistrict],
      officers: [
        { membership_id: 70, officer_id: 9, officer: 'Officer One', staff_id: 'STAFF-001', is_team_lead: true, primary_district_id: 2, primary_district: 'District One' },
        { membership_id: 71, officer_id: 10, officer: 'Officer Two', staff_id: 'STAFF-002', is_team_lead: false, primary_district_id: 3, primary_district: 'District Two' },
      ],
    }
    await renderOrganization({
      ...base,
      regions: base.regions.map((region) => ({ ...region, districts: [...region.districts, secondDistrict], teams: [team] })),
      districts: [...base.districts, secondDistrict],
      teams: [team],
      officers: [
        { id: 9, full_name: 'Officer One', current_team_id: 7 },
        { id: 10, full_name: 'Officer Two', current_team_id: 7 },
      ],
    })
    await clickButton('Team Leads & Officers')

    const search = mount.querySelector('input[placeholder="Search officer, staff ID, Team Lead, District, County or Region"]')
    expect(search).not.toBeNull()
    await setInputValue(search, 'STAFF-002')
    expect(mount.textContent).toContain('Officer Two')
    expect(mount.textContent).not.toContain('Officer One')
    expect(mount.textContent).toContain('1 of 2 members')

    await setInputValue(search, '')
    const teamFilter = mount.querySelector('select[aria-label="Filter memberships by team"]')
    const districtFilter = mount.querySelector('select[aria-label="Filter memberships by primary district"]')
    await setSelectValue(teamFilter, '7')
    await setSelectValue(districtFilter, '3')
    expect(mount.textContent).toContain('Officer Two')
    expect(mount.textContent).not.toContain('Officer One')
  })

  it('shows a clearable no-results state for membership search and filters', async () => {
    await renderOrganization(organizationFixture())
    await clickButton('Team Leads & Officers')

    await setInputValue(mount.querySelector('input[placeholder="Search officer, staff ID, Team Lead, District, County or Region"]'), 'not found')
    expect(mount.textContent).toContain('No memberships match your search or filters')
    await clickButton('Clear search and filters')
    expect(mount.querySelector('input[placeholder="Search officer, staff ID, Team Lead, District, County or Region"]').value).toBe('')
    expect(mount.textContent).toContain('Officer One')
  })

  it('paginates membership history without changing the selected workspace', async () => {
    await renderOrganization(organizationFixture({
      membership_history_pagination: { current_page: 1, last_page: 2, total: 21 },
      membership_history: [{ id: 1, officer: 'Officer One', team: 'Existing Team', primary_district: 'District One' }],
    }))
    await clickButton('Team Leads & Officers')
    await clickButton('Next')

    expect(mockApiGet).toHaveBeenLastCalledWith('/enforcement/organization?page=1&membership_page=2')
    expect(mount.textContent).toContain('Workspace · Team Leads & Officers')
  })

  it('distinguishes teams with no memberships from teams with membership requests pending approval', async () => {
    const organization = organizationFixture()
    const teamWithoutMemberships = { ...organization.teams[0], officers: [] }
    await renderOrganization({
      ...organization,
      regions: organization.regions.map((region) => ({ ...region, teams: [teamWithoutMemberships] })),
      teams: [teamWithoutMemberships],
    })
    await clickButton('Team Leads & Officers')
    expect(mount.textContent).toContain('No memberships have been created for these teams yet.')

    await renderOrganization({
      ...organization,
      regions: organization.regions.map((region) => ({ ...region, teams: [teamWithoutMemberships] })),
      teams: [teamWithoutMemberships],
      recommendations: [{
        id: 72,
        change_type: 'assign_officer',
        payload: { team_id: 7, officer_id: 9, primary_district_id: 2 },
        status: 'pending',
      }],
    })
    await clickButton('Team Leads & Officers')
    expect(mount.textContent).toContain('No approved team memberships are available yet. 1 officer assignment is pending review in Organization Overview.')
  })

  it('retries a failed organization load without requiring a page refresh', async () => {
    mockApiGet
      .mockRejectedValueOnce(new Error('Network unavailable'))
      .mockResolvedValueOnce({ data: { data: organizationFixture() } })

    await act(async () => root.render(<OrganizationTab />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mount.textContent).toContain('Network unavailable')
    expect(Array.from(mount.querySelectorAll('button')).some((button) => button.textContent.includes('Retry Loading'))).toBe(true)
    await clickButton('Retry Loading')
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mockApiGet).toHaveBeenCalledTimes(2)
    expect(mount.textContent).toContain('Team Management')
    expect(Array.from(mount.querySelectorAll('button')).some((button) => button.textContent.includes('Retry Loading'))).toBe(false)
  })

  it('preserves the selected workspace and search when retrying a failed background refresh', async () => {
    const organization = organizationFixture({
      recommendations: [{
        id: 73,
        change_type: 'create_district',
        payload: { name: 'Pending District' },
        status: 'pending',
        can_review: true,
        submitted_by: 'Reviewer',
      }],
    })
    mockApiGet
      .mockResolvedValueOnce({ data: { data: organization } })
      .mockRejectedValueOnce(new Error('Refresh failed'))
      .mockResolvedValueOnce({ data: { data: organization } })
    mockApiPost.mockResolvedValue({ data: { data: { status: 'approved' } } })

    await act(async () => root.render(<OrganizationTab />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))
    await clickButton('Organization Overview')
    const search = mount.querySelector('input[placeholder="Search organization overview"]')
    await setInputValue(search, 'Pending District')
    await clickButton('Approve request')
    await clickButton('Confirm approval')
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mount.textContent).toContain('Refresh failed')
    expect(mount.querySelector('input[placeholder="Search organization overview"]').value).toBe('Pending District')
    expect(mount.textContent).toContain('Workspace · Organization Overview')

    await clickButton('Retry Loading')
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mount.querySelector('input[placeholder="Search organization overview"]').value).toBe('Pending District')
    expect(mount.textContent).toContain('Workspace · Organization Overview')
    expect(mount.textContent).not.toContain('Refresh failed')
  })

  it('requires managers to confirm the accurate impact of replacing a Team Lead', async () => {
    const base = organizationFixture()
    await renderOrganization({
      ...base,
      officers: [
        { id: 9, full_name: 'Officer One', current_team_id: 7, current_team: 'Existing Team' },
        { id: 10, full_name: 'Officer Two', current_team_id: null },
      ],
    })
    mockApiPost.mockResolvedValue({
      data: { data: { status: 'approved' }, message: 'Organization change applied by the Enforcement Manager.' },
    })
    await clickButton('Team Leads & Officers')
    await clickWorkspaceAction('Assign Officer')

    const dialog = mount.querySelector('[role="dialog"]')
    const teamSelect = Array.from(dialog.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent === 'Select a Team'))
    await setSelectValue(teamSelect, '7')
    const officerSelect = Array.from(dialog.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent.includes('Select an officer')))
    await setSelectValue(officerSelect, '10')
    const leadCheckbox = Array.from(dialog.querySelectorAll('input[type="checkbox"]')).find((input) =>
      input.parentElement.textContent.includes('Designate as Team Lead'))
    await act(async () => leadCheckbox.click())
    await setInputValue(dialog.querySelector('input[placeholder="Explain the Team Lead assignment"]'), 'Assigning the next Team Lead')

    expect(mount.textContent).toContain('Confirm Team Lead replacement')
    expect(mount.textContent).toContain('Existing Team — Region One')
    expect(mount.textContent).toContain('New Team Lead')
    expect(mount.textContent).toContain('Officer Two')
    expect(mount.textContent).toContain('Current Team Lead')
    expect(mount.textContent).toContain('Officer One')
    expect(mount.textContent).toContain('remain on this team as ordinary officer memberships')

    await clickButton('Submit assign officer')
    expect(mockApiPost).not.toHaveBeenCalled()
    expect(mount.textContent).toContain('Confirm the Team Lead replacement')

    const confirmation = dialog.querySelector('section[aria-label="Team Lead replacement impact"] input[type="checkbox"]')
    await act(async () => confirmation.click())
    await clickButton('Submit assign officer')

    expect(mockApiPost).toHaveBeenCalledWith('/enforcement/organization/recommendations', {
      change_type: 'assign_officer',
      team_id: 7,
      officer_id: 10,
      primary_district_id: 2,
      is_team_lead: true,
      reason: 'Assigning the next Team Lead',
    })
    expect(mount.querySelector('[role="dialog"]')).toBeNull()
  })

  it('shows and confirms the current and proposed context before an officer reassignment', async () => {
    const base = organizationFixture()
    const destinationDistrict = { id: 3, name: 'District Two', region_id: 1, county_id: 4, county: 'Central County', county_mapping_status: 'verified', is_active: true, region: 'Region One', classification: 'Urban' }
    const destinationTeam = {
      ...base.teams[0],
      id: 8,
      name: 'Destination Team',
      districts: [destinationDistrict],
      officers: [],
    }
    const sourceTeam = {
      ...base.teams[0],
      officers: [{ membership_id: 70, officer_id: 9, officer: 'Officer One', staff_id: 'STAFF-001', is_team_lead: true, primary_district_id: 2, primary_district: 'District One' }],
    }
    await renderOrganization({
      ...base,
      regions: base.regions.map((region) => ({ ...region, districts: [...region.districts, destinationDistrict], teams: [sourceTeam, destinationTeam] })),
      districts: [...base.districts, destinationDistrict],
      teams: [sourceTeam, destinationTeam],
      officers: [{ id: 9, full_name: 'Officer One', staff_id: 'STAFF-001', current_team_id: 7, current_team: 'Existing Team' }],
    })
    mockApiPost.mockResolvedValue({ data: { data: { status: 'approved' }, message: 'Officer reassigned.' } })
    await clickButton('Team Leads & Officers')
    await clickWorkspaceAction('Reassign Officer')

    const dialog = mount.querySelector('[role="dialog"]')
    const teamSelect = Array.from(dialog.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent === 'Select a Team'))
    await setSelectValue(teamSelect, '8')
    const officerSelect = Array.from(dialog.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent.includes('Select an officer')))
    await setSelectValue(officerSelect, '9')

    expect(dialog.textContent).toContain('Current assignment')
    expect(dialog.textContent).toContain('Existing Team · Region One → Central County → District One')
    expect(dialog.textContent).toContain('Destination Team · Region One → Central County → District Two')
    expect(dialog.textContent).toContain('This does not move or change any tasks')

    await setInputValue(dialog.querySelector('input[placeholder="Explain why this officer is being reassigned"]'), 'Operational coverage change')
    const confirmation = dialog.querySelector('input[aria-required="true"]')
    await act(async () => confirmation.click())
    await clickButton('Submit reassign officer')

    expect(mockApiPost).toHaveBeenCalledWith('/enforcement/organization/recommendations', expect.objectContaining({
      change_type: 'reassign_officer',
      team_id: 8,
      officer_id: 9,
      primary_district_id: 3,
      reason: 'Operational coverage change',
      effective_date: expect.any(String),
    }))
    expect(mount.textContent).toContain('Workspace · Team Leads & Officers')
    expect(mount.querySelector('[role="dialog"]')).toBeNull()
  })

  it('hides structural and assignment actions without permission or required records', async () => {
    await renderOrganization(organizationFixture({
      can_manage: false,
      can_recommend: false,
      can_administer_geography: false,
      can_assign_supervisor: false,
    }))

    for (const [stage, action] of [
      ['Tax Regions', 'Add Tax Region'],
      ['County Management', 'Add County'],
      ['District Assignment', 'Add District'],
      ['Regional Supervisors', 'Assign Supervisor'],
      ['Enforcement Teams', 'Create Team'],
      ['Enforcement Teams', 'Configure Team Districts'],
      ['Team Leads & Officers', 'Assign Officer'],
    ]) {
      await clickButton(stage)
      expect(mount.querySelector(`button[aria-label="${action}"]`), `${action} must be hidden in ${stage}`).toBeNull()
    }

    await renderOrganization(organizationFixture({
      regions: [],
      districts: [],
      teams: [],
      can_administer_geography: true,
      can_assign_supervisor: true,
    }))
    await clickButton('Regional Supervisors')
    expect(mount.querySelector('button[aria-label="Assign Supervisor"]')).toBeNull()
    await clickButton('Enforcement Teams')
    expect(mount.querySelector('button[aria-label="Create Team"]')).toBeNull()
    expect(mount.querySelector('button[aria-label="Configure Team Districts"]')).toBeNull()
    await clickButton('Team Leads & Officers')
    expect(mount.querySelector('button[aria-label="Assign Officer"]')).toBeNull()
  })

  it('preserves region search and edit actions alongside the new creation action', async () => {
    await renderOrganization(organizationFixture())
    await clickButton('Tax Regions')

    const search = mount.querySelector('input[placeholder="Search tax regions"]')
    expect(search).not.toBeNull()
    const setSearchValue = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set
    await act(async () => {
      setSearchValue.call(search, 'missing')
      search.dispatchEvent(new Event('input', { bubbles: true }))
    })
    expect(mount.textContent).toContain('No matching regions')
    await act(async () => {
      setSearchValue.call(search, '')
      search.dispatchEvent(new Event('input', { bubbles: true }))
    })
    expect(mount.textContent).toContain('Region One')
    await clickButton('Edit region')
    expect(mount.querySelector('#org-dialog-title')?.textContent).toBe('Update tax region')
  })

  it('displays district recommendations as readable details instead of raw JSON', async () => {
    mockApiGet.mockResolvedValue({
      data: {
        data: {
          can_manage: true,
          can_recommend: false,
          can_review: false,
          can_administer_geography: true,
          can_assign_supervisor: true,
          teams: [],
          districts: [],
          officers: [],
          supervisors: [],
          recommendations: [{
            id: 1,
            change_type: 'create_district',
            payload: { name: 'PAYNESVILLE TAX DISTRICT' },
            status: 'pending',
            submitted_by: 'Mr. Doe',
            submitted_at: '2026-10-30T08:52:48.000Z',
          }],
        },
      },
    })

    await act(async () => root.render(<OrganizationTab />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))
    await clickButton('Organization Overview')

    expect(mount.textContent).toContain('District')
    expect(mount.textContent).toContain('PAYNESVILLE TAX DISTRICT')
    expect(mount.querySelector('pre')).toBeNull()
  })

  it('shows routine structural changes as immediate for an Enforcement Manager', async () => {
    mockApiGet.mockResolvedValue({
      data: {
        data: {
          can_manage: true,
          can_recommend: false,
          can_review: false,
          is_system_administrator: false,
          can_administer_geography: true,
          can_assign_supervisor: true,
          teams: [],
          districts: [],
          officers: [],
          supervisors: [],
          recommendations: [],
        },
      },
    })

    await act(async () => root.render(<OrganizationTab />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    expect(mount.textContent).toContain('Team Management')
    await clickButton('Create Tax Region')
    expect(mount.querySelector('[role="dialog"]')).not.toBeNull()
    expect(mount.textContent).toContain('applied immediately and recorded')
    expect(mount.querySelector('button[aria-pressed="true"]')).not.toBeNull()
  })

  it('explains that System Administrator controlled actions execute directly with audit', async () => {
    await renderOrganization(organizationFixture({
      is_system_administrator: true,
    }))
    await clickButton('Regional Supervisors')
    await clickWorkspaceAction('Assign Supervisor')

    expect(mount.textContent).toContain('applied directly by the System Administrator')
    expect(mount.textContent).toContain('recorded for audit')
    expect(mount.textContent).not.toContain('pending until an Assistant Commissioner approves it')
  })

  it('offers a Supervisor team recommendation to the responsible Manager', async () => {
    mockApiGet.mockResolvedValue({
      data: {
        data: {
          can_manage: true,
          can_recommend: false,
          can_review: false,
          can_review_membership: true,
          teams: [],
          districts: [],
          officers: [],
          supervisors: [],
          recommendations: [{
            id: 8,
            change_type: 'update_team',
            payload: { team_id: 1, name: 'Updated team' },
            status: 'pending',
            submitted_by: 'Regional Supervisor',
            can_review: true,
          }],
        },
      },
    })

    await act(async () => root.render(<OrganizationTab />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))
    await clickButton('Organization Overview')

    expect(mount.textContent).toContain('Approve')
    expect(mount.textContent).toContain('Reject')
  })

  it('closes the review confirmation and shows the decision after approval', async () => {
    const pending = {
      can_manage: false,
      can_review: true,
      regions: [],
      districts: [],
      teams: [],
      officers: [],
      supervisors: [],
      recommendations: [{
        id: 8,
        change_type: 'create_district',
        payload: { name: 'Paynesville Tax District' },
        status: 'pending',
        can_review: true,
      }],
    }
    const approved = {
      ...pending,
      recommendations: [{
        ...pending.recommendations[0],
        status: 'approved',
      }],
    }
    mockApiGet
      .mockResolvedValueOnce({ data: { data: pending } })
      .mockResolvedValueOnce({ data: { data: approved } })
    mockApiPost.mockResolvedValue({ data: { data: { status: 'approved' } } })

    await act(async () => root.render(<OrganizationTab />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))
    await clickButton('Organization Overview')
    await clickButton('Approve request')
    expect(mount.querySelector('[role="dialog"]')).not.toBeNull()
    await clickButton('Confirm approval')

    expect(mockApiPost).toHaveBeenCalledWith('/enforcement/organization/recommendations/8/approve', {})
    expect(mount.querySelector('[role="dialog"]')).toBeNull()
    expect(mount.textContent).toContain('Recommendation approved.')
    expect(mount.textContent).toContain('approved')
    expect(mount.textContent).toContain('Paynesville Tax District')
  })

  it('creates a Team without requiring bundled Team Lead or officer assignments', async () => {
    mockApiGet.mockResolvedValue({
      data: {
        data: {
          can_manage: true,
          can_recommend: false,
          can_review: false,
          is_system_administrator: false,
          can_administer_geography: true,
          can_assign_supervisor: true,
          regions: [{ id: 1, name: 'Region One', classification: 'Urban', is_active: true, supervisor_id: 5, supervisor_active: true, supervisor: 'Sup One', districts: [], counties: [{ id: 4, name: 'Central County', region_id: 1, region: 'Region One', is_active: true }] }],
          counties: [{ id: 4, name: 'Central County', region_id: 1, region: 'Region One', is_active: true }],
          districts: [{ id: 2, name: 'District One', region_id: 1, county_id: 4, county: 'Central County', county_mapping_status: 'verified', is_active: true, region: 'Region One', classification: 'Urban' }],
          officers: [{ id: 9, full_name: 'Officer One', current_team_id: null }],
          teams: [],
          supervisors: [],
          recommendations: [],
        },
      },
    })

    await act(async () => root.render(<OrganizationTab />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    await clickButton('Enforcement Teams')
    await clickButton('Create Enforcement Team')

    expect(mount.querySelector('[role="dialog"]')).not.toBeNull()
    expect(mount.textContent).toContain('Team Lead')
    expect(mount.textContent).not.toContain('Team Lead (optional)')
    expect(mount.textContent).not.toContain('Additional officers')
    expect(mount.textContent).toContain('created without changing personnel assignments')
    expect(mount.querySelector('select[required]')).not.toBeNull()
  })

  it('shows district assignments awaiting AC approval and excludes them from duplicate requests', async () => {
    const organization = {
      can_manage: true,
      can_administer_geography: true,
      regions: [{ id: 3, name: 'Central Region', classification: 'Urban', is_active: true, districts: [] }],
      districts: [
        { id: 10, name: 'Central Monrovia District', is_active: true, region_id: null },
        { id: 11, name: 'Paynesville Tax District', is_active: true, region_id: null },
      ],
      teams: [],
      officers: [],
      supervisors: [],
      recommendations: [],
    }
    const pending = {
      ...organization,
      recommendations: [{
        id: 24,
        change_type: 'assign_districts_to_region',
        payload: { region_id: 3, district_ids: [10, 11] },
        status: 'pending',
      }],
    }
    mockApiGet
      .mockResolvedValueOnce({ data: { data: organization } })
      .mockResolvedValueOnce({ data: { data: pending } })
    mockApiPost.mockResolvedValue({
      data: { message: 'Organization change submitted for review.' },
    })

    await act(async () => root.render(<OrganizationTab />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    await clickButton('District Assignment')
    await clickWorkspaceAction('Assign Districts')
    const dialog = mount.querySelector('[role="dialog"]')
    const regionSelect = Array.from(dialog.querySelectorAll('select')).find((select) =>
      Array.from(select.options).some((option) => option.textContent === 'Select a region'))
    const districtSelect = dialog.querySelector('select[multiple]')
    await act(async () => {
      regionSelect.value = '3'
      regionSelect.dispatchEvent(new Event('change', { bubbles: true }))
    })
    await act(async () => {
      for (const option of districtSelect.options) option.selected = true
      districtSelect.dispatchEvent(new Event('change', { bubbles: true }))
    })
    await clickButton('Submit assign districts to region')

    expect(mockApiPost).toHaveBeenCalledWith('/enforcement/organization/recommendations', {
      change_type: 'assign_districts_to_region',
      region_id: 3,
      district_ids: [10, 11],
    })
    expect(mount.querySelector('[role="dialog"]')).toBeNull()
    expect(mount.textContent).toContain('Workspace · District Assignment')
    await clickButton('Organization Overview')
    expect(mount.textContent).toContain('Approvals & recommendations')
    expect(mount.textContent).toContain('Assign districts to region')
    expect(mount.textContent).toContain('Central Region')
    await clickButton('District Assignment')
    expect(mount.textContent).toContain('2 districts are pending Assistant Commissioner approval.')
    expect(mount.textContent).toContain('Pending Region approval · Central Region')
    expect(Array.from(mount.querySelectorAll('button')).some((button) => button.textContent.includes('Assign districts'))).toBe(false)
  })

  it('does not offer district creation to an Enforcement Supervisor', async () => {
    mockApiGet.mockResolvedValue({
      data: {
        data: {
          can_manage: false,
          can_recommend: true,
          can_review: false,
          teams: [],
          districts: [],
          officers: [],
          supervisors: [],
          recommendations: [],
        },
      },
    })

    await act(async () => root.render(<OrganizationTab />))
    await act(async () => new Promise((resolve) => setTimeout(resolve, 0)))

    await clickButton('District Assignment')
    expect(mount.textContent).toContain('No Tax Districts yet')
    expect(mount.querySelector('button[aria-label="Close dialog"]')).toBeNull()
    expect(mount.textContent).not.toContain('Add Tax District')
    await clickButton('Enforcement Teams')
    expect(mount.textContent).toContain('No approved teams yet')
    expect(mount.textContent).not.toContain('Create Enforcement Team')
  })
})
