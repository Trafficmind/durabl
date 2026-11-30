import { __ } from 'lib/i18n';

import { Toggle } from 'components/Toggle';
import { InfoTooltip } from 'components/InfoTooltip';
import { clickableRowProps } from '../../../../../lib/rowClick';
import { useForceHttps } from './hooks/useForceHttps';

import styles from './force-https-card.module.css';

const ForceHttpsCard = () => {
	const { forceHttps, unknown, handleToggle, disabled, rowAction } =
		useForceHttps();

	return (
		<div className={ styles.control } { ...clickableRowProps( rowAction ) }>
			<span className={ styles.title }>
				<InfoTooltip
					tooltip={ __(
						'Redirect all HTTP traffic to secure HTTPS connections'
					) }
					iconSize={ 20 }
				/>
				{ __( 'Always use HTTPS' ) }
			</span>
			<Toggle
				active={ forceHttps }
				unknown={ unknown }
				disabled={ disabled }
				onClick={ handleToggle }
				label={ __( 'Always use HTTPS' ) }
			/>
		</div>
	);
};

export default ForceHttpsCard;
