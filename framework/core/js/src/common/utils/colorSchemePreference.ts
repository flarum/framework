import { ColorScheme } from '../components/ThemeMode';

/**
 * How a user's own choice of the "auto" scheme is stored. `auto` itself only
 * means they never chose: it is the preference's default, and is saved along
 * with any other preference.
 */
const SYSTEM_PREFERENCE = 'system';

export function toColorSchemePreference(scheme: ColorScheme | string): string {
  return scheme === ColorScheme.Auto ? SYSTEM_PREFERENCE : scheme;
}

/**
 * The scheme a user chose, or `null` when they never did.
 */
export function fromColorSchemePreference(preference: string | null | undefined): ColorScheme | string | null {
  if (!preference || preference === ColorScheme.Auto) return null;

  return preference === SYSTEM_PREFERENCE ? ColorScheme.Auto : preference;
}
