/**
 * Whether a menu that would run past the bottom of the viewport opens upward.
 * Only when it then fits above its trigger: a menu cut off at the top cannot
 * be scrolled into view, while one running past the bottom can. `Dropdown`'s
 * menus and `Select`'s list both open by this rule.
 *
 * @param {{top: number, bottom: number, height: number}} menu           The menu's box, opened downward.
 * @param {{top: number}}                                 trigger        The trigger's box.
 * @param {number}                                        viewportHeight
 * @return {boolean} True to open the menu upward.
 */
export const opensUpward = ( menu, trigger, viewportHeight ) =>
	menu.bottom > viewportHeight && trigger.top - menu.height >= 0;
