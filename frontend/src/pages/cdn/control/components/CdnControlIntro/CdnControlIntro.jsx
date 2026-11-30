import { __ } from 'lib/i18n';

import { Button } from 'components/Button';
import { UnplugIcon } from 'assets/icons';
import { CdnStateCard } from '../CdnStateCard';
import { useCdnControlIntro } from './hooks/useCdnControlIntro';

/**
 * What the Control tab says under its header: the account state card when the
 * account is not connected.
 */
export const CdnControlIntro = () => {
	const { notConnected, canConnect, handleConnect } = useCdnControlIntro();

	if ( ! notConnected ) {
		return null;
	}

	return (
		<CdnStateCard
			icon={ <UnplugIcon size={ 28 } /> }
			tone="caution"
			title={ __( 'Trafficmind account disconnected' ) }
			text={ __(
				'Connect your Trafficmind account in Settings to configure CDN storage and delivery'
			) }
			action={
				canConnect && (
					<Button onClick={ handleConnect }>
						{ __( 'Connect account' ) }
					</Button>
				)
			}
		/>
	);
};
