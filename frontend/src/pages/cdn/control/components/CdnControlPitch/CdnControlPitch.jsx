import { CdnHowItWorks } from '../CdnHowItWorks';
import { CdnPingByLocation } from '../CdnPingByLocation';

import cdnStyles from '../../../cdn.module.css';

/**
 * The product pitch that opens every CDN tab, above the page header: How it
 * works over Latency by visitor location (Figma 11418:307373), or beside it on a
 * wide screen (Figma 10786:201531).
 */
export const CdnControlPitch = () => (
	<div className={ cdnStyles.controlIntro }>
		<CdnHowItWorks />
		<CdnPingByLocation />
	</div>
);
