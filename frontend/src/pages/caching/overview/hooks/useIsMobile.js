import useMediaQuery from 'lib/useMediaQuery';

// The page's mobile breakpoint — matches the token overrides in
// assets/tokens.css.
export const MOBILE_QUERY = '(max-width: 782px)';

/**
 * Whether the viewport is within the page's mobile breakpoint (the JS side of
 * the assets/tokens.css media query, for values that live in component props).
 */
export const useIsMobile = () => useMediaQuery( MOBILE_QUERY );
