import { Select } from 'components/Select';
import { Toggle } from 'components/Toggle';
import { PageContainer } from 'components/PageContainer';
import { PageToggle } from 'components/PageToggle';
import { __ } from 'lib/i18n';
import { clickableRowProps } from '../../../../../lib/rowClick';
import { MIN_TLS_VERSION_OPTIONS } from '../../constants';
import { useHttpsTlsConnections } from './hooks/useHttpsTlsConnections';

import styles from './https-tls-connections-card.module.css';

const HttpsTlsConnectionsCard = () => {
	const {
		minTlsVersion,
		useTls13,
		automaticHttpsRewrites,
		disabled,
		unknown,
		placeholder,
		handleChangeMinTls,
		handleToggleTls13,
		handleToggleRewrites,
		tls13RowAction,
		rewritesRowAction,
	} = useHttpsTlsConnections();

	return (
		<PageContainer wrap="wrap">
			<PageToggle
				title={ __( 'Minimum TLS version' ) }
				subtitle={ __(
					'Set the minimum TLS version accepted for HTTPS connections'
				) }
				className={ styles.firstToggle }
			>
				<Select
					options={ MIN_TLS_VERSION_OPTIONS }
					value={ minTlsVersion }
					placeholder={ placeholder }
					onChange={ handleChangeMinTls }
					className={ styles.select }
					disabled={ disabled }
				/>
			</PageToggle>

			<div
				className={ styles.tile }
				{ ...clickableRowProps( tls13RowAction ) }
			>
				<PageToggle
					title={ __( 'TLS 1.3' ) }
					active={ !! useTls13 && ! unknown }
					subtitle={ __(
						'Enable TLS 1.3 where supported for modern encryption and connection performance'
					) }
					className={ styles.tileCard }
				>
					<Toggle
						active={ !! useTls13 }
						unknown={ unknown }
						disabled={ disabled }
						onClick={ handleToggleTls13 }
						label={ __( 'TLS 1.3' ) }
					/>
				</PageToggle>
			</div>

			<div
				className={ styles.tile }
				{ ...clickableRowProps( rewritesRowAction ) }
			>
				<PageToggle
					active={ !! automaticHttpsRewrites && ! unknown }
					title={ __( 'Automatic HTTPS rewrites' ) }
					subtitle={ __(
						'Upgrade eligible HTTP resources to HTTPS to reduce mixed-content warnings'
					) }
					className={ styles.tileCard }
				>
					<Toggle
						active={ !! automaticHttpsRewrites }
						unknown={ unknown }
						disabled={ disabled }
						onClick={ handleToggleRewrites }
						label={ __( 'Automatic HTTPS rewrites' ) }
					/>
				</PageToggle>
			</div>
		</PageContainer>
	);
};

export default HttpsTlsConnectionsCard;
