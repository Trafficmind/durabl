import { __ } from 'lib/i18n';

import { CachingHowItWorks } from '../CachingHowItWorks';
import { CachingPotential } from '../CachingPotential';
import { CachedAutomatically } from '../CachedAutomatically';

import cachingStyles from '../../../caching.module.css';

export const CachingOverviewIntro = ( { period } ) => (
	<div
		className={ cachingStyles.overviewIntro }
		aria-label={ __( 'Caching overview' ) }
	>
		<CachingHowItWorks />
		<div className={ cachingStyles.overviewIntroSide }>
			<CachingPotential period={ period } />
			<CachedAutomatically />
		</div>
	</div>
);
