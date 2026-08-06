import type {MantineColorsTuple} from "@mantine/core";

/**
 * Tikety brand palette.
 *
 * Source of truth: the official Tikety brand specification.
 *   Primary blue .......... #006dbf
 *   Ink / wordmark ........ #001019 (secondary dark #000c16)
 *   Blue tints ............ #4d99d2, #99c5e5, #d1e5f3, #f3f8fc
 *   Deep accents .......... #00005b, #222271, #8585b1
 *   Type .................. Open Sans (primary), Roboto (secondary)
 */

export const BRAND_PRIMARY_COLOR = '#006dbf';
export const BRAND_INK_COLOR = '#001019';
export const BRAND_INK_COLOR_DARK = '#000c16';
export const BRAND_DEEP_ACCENT_COLOR = '#00005b';

/**
 * Mantine expects exactly 10 shades, ordered lightest (0) to darkest (9).
 * Shade 8 is the brand blue because the Mantine theme sets `primaryShade: 8`.
 */
export const BRAND_PRIMARY_SHADES: MantineColorsTuple = [
    '#f3f8fc', // 0 - brand tint (lightest)
    '#e6f1f9', // 1
    '#d1e5f3', // 2 - brand tint
    '#b3d3ec', // 3
    '#99c5e5', // 4 - brand tint
    '#73aedb', // 5
    '#4d99d2', // 6 - brand tint
    '#2683c6', // 7
    '#006dbf', // 8 - brand primary
    '#003a66', // 9 - deep navy, used for body text and dark surfaces
];

/**
 * Secondary ramp built from the brand deep accents. Shade 9 pairs with the
 * primary shade 9 in the app header/sidebar gradients.
 */
export const BRAND_SECONDARY_SHADES: MantineColorsTuple = [
    '#f2f2f7', // 0
    '#e0e0ec', // 1
    '#c6c6dd', // 2
    '#a8a8c8', // 3
    '#8585b1', // 4 - brand deep accent
    '#6b6b9d', // 5
    '#525289', // 6
    '#3a3a7b', // 7
    '#222271', // 8 - brand deep accent
    '#00005b', // 9 - brand deep accent
];

export const BRAND_FONT_FAMILY = "'Open Sans', 'Roboto', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif";

export const BRAND_LOGO_LIGHT = '/logos/tikety-logo-white.svg';
export const BRAND_LOGO_DARK = '/logos/tikety-logo.svg';
export const BRAND_FAVICON = '/favicon.svg';
export const BRAND_APP_NAME = 'Tikety';
