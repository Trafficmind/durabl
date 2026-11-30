import { __ } from 'lib/i18n';
import { PageCard } from 'components/PageCard';

import { EdgeDiagram } from './EdgeDiagram';

import styles from './styles.module.css';

/**
 * The page's lead: what the edge does, beside the diagram of a request being
 * decided there before it reaches WordPress.
 */
export const StopAttacks = () => (
	<PageCard contentClassName={ styles.lead }>
		<div className={ styles.intro }>
			<h2 className={ styles.title }>
				{ __( 'Mitigate malicious traffic at the network edge' ) }
			</h2>
			<p className={ styles.text }>
				{ __(
					'Trafficmind filters and mitigates network and application-layer attacks before traffic reaches your host. Allowed requests continue to WordPress and its configured Durabl firewall rules.'
				) }
			</p>
		</div>
		<div className={ styles.panel }>
			<EdgeDiagram />
		</div>
	</PageCard>
);
