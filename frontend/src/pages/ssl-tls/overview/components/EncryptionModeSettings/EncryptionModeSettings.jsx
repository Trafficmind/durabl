import { __ } from 'lib/i18n';

import { Select } from 'components/Select';
import { NoData } from 'components/NoData';
import { ENCRYPTION_MODE_OPTIONS } from '../../constants';
import { ConnectionDiagram } from '../ConnectionDiagram';
import { useEncryptionModeSettings } from './hooks/useEncryptionModeSettings';
import { PageCard } from 'components/PageCard';
import { TlsTrafficAnalytics } from '../TlsTrafficAnalytics';

import styles from './encryption-mode-settings.module.css';

const EncryptionModeSettings = () => {
	const {
		mode,
		handleModeChange,
		disabled,
		loading,
		unavailable,
		unknown,
		placeholder,
	} = useEncryptionModeSettings();

	return (
		// The card's own header, so it gets the line under it that the
		// Certificates card beside it has. The title stays — it names the card
		// either way. Only the selector goes: it reads the mode off the settings
		// payload, so with that read failed there is nothing to select between.
		<PageCard
			className={ styles.card }
			headClassName={ styles.head }
			titleClassName={ styles.title }
			contentClassName={ styles.body }
			title={ __( 'Encryption mode' ) }
			actions={
				! unavailable && (
					<Select
						options={ ENCRYPTION_MODE_OPTIONS }
						value={ mode }
						placeholder={ placeholder }
						onChange={ handleModeChange }
						className={ styles.select }
						disabled={ disabled }
					/>
				)
			}
		>
			{ /* No mode to diagram while unknown — the padlock state would
			     otherwise read as a real, if unencrypted, answer. A read the
			     missing domain withholds shows "Data unavailable" like a failed
			     one; loading outranks both. Height matches ConnectionDiagram's
			     own `.node` (95px) so the card doesn't resize when swapping
			     between the two. */ }
			{ unknown ? (
				<NoData
					height={ 95 }
					isLoading={ loading }
					unavailable
					unavailableText={ __(
						'SSL configuration data is currently unavailable for this domain'
					) }
				/>
			) : (
				<ConnectionDiagram mode={ mode } />
			) }
			<TlsTrafficAnalytics />
		</PageCard>
	);
};

export default EncryptionModeSettings;
