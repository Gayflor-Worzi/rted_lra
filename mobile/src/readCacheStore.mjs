function modulesToInvalidate(module) {
  return module === 'tasks' || module === 'task_detail'
    ? ['tasks', 'task_detail']
    : [module]
}

export async function deleteModuleReadCaches(db, module, userId) {
  for (const cacheModule of modulesToInvalidate(module)) {
    await db.runAsync(
      'DELETE FROM read_cache WHERE module = ? AND user_id = ?',
      cacheModule,
      String(userId),
    )
  }
}
