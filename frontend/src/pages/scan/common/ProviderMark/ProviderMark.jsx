import styles from '../../scan.module.css';
import { useProviderMark } from './hooks/useProviderMark';

/**
 * A reputation provider's 28px mark: its logo where the design has one,
 * otherwise its initials on a coloured circle. A logo that fails to load falls
 * back to the initials too, so the row never shows a broken image.
 *
 * @param {Object} root0
 * @param {string} root0.name Provider name.
 * @param {string} [root0.id] The row's provider id (Domain Reputation rows).
 */
export const ProviderMark = ( { name, id } ) => {
	const { logo, onLogoError, initials, background, color } = useProviderMark(
		id,
		name
	);
	if ( logo ) {
		return (
			<span
				className={ `${ styles.repMark } ${
					logo.full ? styles.repMarkFull : ''
				}` }
			>
				<img src={ logo.src } alt="" onError={ onLogoError } />
			</span>
		);
	}
	return (
		<span
			className={ styles.repInitials }
			style={ { background, color } }
			aria-hidden="true"
		>
			{ initials }
		</span>
	);
};
