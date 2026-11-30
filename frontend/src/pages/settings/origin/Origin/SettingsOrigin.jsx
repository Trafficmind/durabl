import { OriginProtection } from '../components/OriginProtection';
import { useSettingsOrigin } from './hooks/useSettingsOrigin';

/**
 * Settings → Origin protection: the PHP-level lock and the web server manual,
 * on a tab of their own rather than under the domain setup — they are what comes
 * after it, once the edge serves the site.
 */
export const SettingsOrigin = () => {
	const { visible, proxyState, host } = useSettingsOrigin();

	if ( ! visible ) {
		return null;
	}

	return <OriginProtection proxyState={ proxyState } host={ host } />;
};
