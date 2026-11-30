/**
 * The stroke an icon needs to render the Tools boards' 1.3px line at `size`
 * pixels: every icon on those boards is drawn at 1.3px whatever its size,
 * while the icons scale their stroke with the box they are drawn on — 24 units
 * for a Lucide icon, fewer for a few hand-drawn ones.
 *
 * @param {number} size  the icon's rendered size in pixels
 * @param {number} [box] the units the icon is drawn on (24 for Lucide)
 * @return {number} the `strokeWidth` to pass
 */
export const boardStroke = ( size, box = 24 ) => ( 1.3 * box ) / size;
