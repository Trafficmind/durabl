/**
 * The Categories header's bulk "Disable" switch, kept pure so its meaning is
 * pinned: it reads on only while every selected category is disabled, and
 * flipping it moves the whole selection to the other state in one request.
 *
 * @param {Array<{enabled: boolean}>} selected The selected rows.
 * @return {{active: boolean, nextEnabled: boolean}} The switch's state, and the
 *         `enabled` value one flip sends for the selection.
 */
export const bulkDisableState = ( selected ) => {
	const active =
		selected.length > 0 && selected.every( ( item ) => ! item.enabled );
	return { active, nextEnabled: active };
};
