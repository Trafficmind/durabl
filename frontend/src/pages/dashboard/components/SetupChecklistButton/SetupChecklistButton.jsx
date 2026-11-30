import classNames from 'classnames';
import { __, _n, sprintf } from 'lib/i18n';

import { Button } from 'components/Button';
import { useSetupChecklistButton } from './hooks/useSetupChecklistButton';
import styles from './styles.module.css';

/**
 * Header button that opens the setup drawer (Figma 11686:123238: the white
 * 44px "Setup Checklist" beside the period selector, with an accent badge
 * counting the steps still to do while any are left).
 */
export const SetupChecklistButton = () => {
	const { visible, remaining, showBadge, open, handleOpen } =
		useSetupChecklistButton();

	if ( ! visible ) {
		return null;
	}

	const remainingLabel = sprintf(
		/* translators: %d: number of setup steps still to do */
		_n(
			'Setup Checklist, %d step left',
			'Setup Checklist, %d steps left',
			remaining
		),
		remaining
	);

	return (
		<Button
			variant="secondary"
			size="lg"
			className={ classNames(
				styles.button,
				! showBadge && styles.plain,
				open && styles.open
			) }
			onClick={ handleOpen }
			ariaExpanded={ open }
			ariaLabel={ showBadge ? remainingLabel : undefined }
			trailingIcon={
				showBadge && (
					<span className={ styles.badge } aria-hidden="true">
						{ remaining }
					</span>
				)
			}
		>
			{ __( 'Setup Checklist' ) }
		</Button>
	);
};
