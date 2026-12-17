export async function persistVerifiedEvidence({
  stage,
  verify,
  promote,
  save,
  readSaved,
  restoreSaved,
  removeSaved,
  removeFile,
  previous,
}) {
  const staged = await stage()
  let finalUri = null
  let saveAttempted = false
  let committed = false
  try {
    const stagedMetadata = await verify(staged.uri)
    finalUri = await promote(staged.uri)
    const finalMetadata = await verify(finalUri)
    if (JSON.stringify(stagedMetadata) !== JSON.stringify(finalMetadata)) {
      throw new Error('Promoted evidence does not match the verified staged file.')
    }

    const metadata = { ...finalMetadata, local_uri: finalUri }
    saveAttempted = true
    await save(metadata)
    const persisted = await readSaved()
    if (!persisted || persisted.local_uri !== finalUri) {
      throw new Error('Encrypted evidence metadata was not persisted.')
    }
    await verify(finalUri)
    committed = true
    let cleanupPending = false
    if (previous?.local_uri && previous.local_uri !== finalUri) {
      try {
        await removeFile(previous.local_uri)
      } catch {
        cleanupPending = true
      }
    }
    return { ...metadata, cleanupPending }
  } catch (error) {
    if (committed) return { local_uri: finalUri, cleanupPending: true }
    if (saveAttempted) {
      try {
        if (previous) await restoreSaved(previous)
        else await removeSaved()
      } catch {
        throw new Error('Encrypted evidence replacement could not be completed safely.')
      }
    }
    if (finalUri && finalUri !== previous?.local_uri) {
      await removeFile(finalUri).catch(() => {})
    }
    throw error
  } finally {
    await removeFile(staged.uri).catch(() => {})
  }
}
