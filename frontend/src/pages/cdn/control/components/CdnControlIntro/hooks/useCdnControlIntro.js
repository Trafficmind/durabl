import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';

const { adminUrls = {} } = window.durabl ?? {};

const PASSIVE = { enabled: false };

export const useCdnControlIntro = () => {
	const { data: status } = useInstallationStatusQuery( PASSIVE );

	const handleConnect = () => {
		if ( adminUrls.settings ) {
			window.location.assign( adminUrls.settings );
		}
	};

	return {
		notConnected: false === status?.connected,
		canConnect: !! adminUrls.settings,
		handleConnect,
	};
};
