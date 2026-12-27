import { ColorScheme } from '../components/ThemeMode';
export declare function toColorSchemePreference(scheme: ColorScheme | string): string;
/**
 * The scheme a user chose, or `null` when they never did.
 */
export declare function fromColorSchemePreference(preference: string | null | undefined): ColorScheme | string | null;
