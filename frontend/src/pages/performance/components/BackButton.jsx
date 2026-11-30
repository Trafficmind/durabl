import classNames from 'classnames';
import { ChevronLeftIcon } from 'assets/icons';
import { __ } from 'lib/i18n';
import styles from '../performance.module.css';

function BackButton( { className = '', onBack } ) {
	return (
		<button
			type="button"
			onClick={ onBack }
			className={ classNames( styles.backButton, className ) }
		>
			<ChevronLeftIcon size={ 20 } strokeWidth={ 1.3 } />
			{ __( 'Performance' ) }
		</button>
	);
}

export default BackButton;
