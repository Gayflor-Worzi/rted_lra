import DiscoveriesTab from './enforcement/DiscoveriesTab'

/**
 * Neutral Property Discoveries route. The shared discovery register is scoped
 * and action-gated server-side by role; this page does not require entry into
 * the Enforcement workspace.
 */
export default function Discoveries() {
  return <DiscoveriesTab title="Property Discoveries" />
}
