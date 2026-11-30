import { SecurityKpis } from '../components/SecurityKpis';
import { ThreatActivity } from '../components/ThreatActivity';
import { ThreatSourcesByCountry } from '../components/ThreatSourcesByCountry';
import { BrowserShareCards } from '../components/BrowserShareCards';
import { useSecurityAnalytics } from './hooks/useSecurityAnalytics';
import { PageContainer } from 'components/PageContainer';

/**
 * Security Events tab. Title, period selector and Print now live in the shared
 * page header, so this tab renders just its content blocks.
 * @param {Object} root0
 * @param {string} root0.period page-level selected period.
 */
export const SecurityEvents = ( { period } ) => {
	const { isInitialized } = useSecurityAnalytics();

	return (
		<PageContainer direction="column">
			<SecurityKpis period={ period } isInitialized={ isInitialized } />

			<ThreatActivity period={ period } />
			<PageContainer wrap="wrap">
				<ThreatSourcesByCountry
					period={ period }
					// Beside the 372px Browsers card down to a 1000px window;
					// there (798px of content) the table would keep 416px, so
					// below its 420px floor the Browsers card wraps to a row
					// of its own and both run full width.
					basis="max(420px, calc(100% - 372px - 20px))"
				/>

				<BrowserShareCards period={ period } basis="372px" />
			</PageContainer>
		</PageContainer>
	);
};
