import app from 'flarum/admin/app';

/**
 * What deleting a user does, as `ErasureModes::default()`; null if it is refused. Read from the
 * admin's settings, which `saveSettings()` keeps current, unlike the forum attributes.
 */
export default function defaultErasureMode(): 'anonymization' | 'deletion' | null {
  const settings = app.data.settings;
  const mode = settings['flarum-gdpr.default-erasure'];

  // A switch that is off is `false`, `''` or `'0'`, depending on where its value comes from.
  if (mode === 'anonymization' && Number(settings['flarum-gdpr.allow-anonymization'])) return mode;
  if (mode === 'deletion' && Number(settings['flarum-gdpr.allow-deletion'])) return mode;

  return null;
}
