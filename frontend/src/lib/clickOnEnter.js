/**
 * Enter presses a checkbox or a radio as Space does, as it presses every switch
 * and button beside them: a browser's checkbox and radio answer Space alone,
 * and Enter in a form would send the form instead. The input's own `onKeyDown`;
 * a caller that has prevented the key's default keeps it, and a disabled input
 * is left alone. A radio already chosen stays as it is (its click changes
 * nothing).
 *
 * @param {KeyboardEvent} event The key on the input.
 */
export const clickOnEnter = ( event ) => {
	if (
		'Enter' !== event.key ||
		event.defaultPrevented ||
		event.currentTarget.disabled
	) {
		return;
	}
	event.preventDefault();
	event.currentTarget.click();
};
