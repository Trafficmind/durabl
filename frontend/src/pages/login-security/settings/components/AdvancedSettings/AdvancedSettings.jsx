import { __ } from 'lib/i18n';
import { ChevronDownIcon } from 'assets/icons';

import { SettingRows } from 'components/SettingRows';
import { useAdvancedSettings } from './hooks/useAdvancedSettings';
import styles from './styles.module.css';

/**
 * A card's "Advanced settings": a heading that folds its rows away.
 *
 * @param {Object}        props
 * @param {string}        props.id   id of the rows, for the heading's `aria-controls`
 * @param {Array<Object>} props.rows see `SettingRows`
 */
export const AdvancedSettings = ( { id, rows } ) => {
	const { open, toggleOpen } = useAdvancedSettings();

	return (
		<section className={ styles.section }>
			<h3 className={ styles.heading }>
				<button
					type="button"
					className={ styles.toggle }
					aria-expanded={ open }
					aria-controls={ id }
					onClick={ toggleOpen }
				>
					{ __( 'Advanced settings' ) }
					<ChevronDownIcon
						size={ 20 }
						className={ open ? styles.chevronOpen : undefined }
					/>
				</button>
			</h3>

			{ open && <SettingRows variant="boxed" id={ id } rows={ rows } /> }
		</section>
	);
};
