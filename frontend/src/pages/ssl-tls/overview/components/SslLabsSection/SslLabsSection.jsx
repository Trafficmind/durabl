import classNames from 'classnames';

import { CurrentCertificateCard } from '../CurrentCertificateCard';
import { SecurityChecksCard } from '../SecurityChecksCard';
import { SslHealthCard } from '../SslHealthCard';
import { SslIssuesCard } from '../SslIssuesCard';

import styles from './ssl-labs-section.module.css';

/**
 * The SSL Labs cards. All four render whether or not the site has a report:
 * before its first check each shows its own layout with empty values, so the
 * section keeps one shape and nothing moves when the first report arrives.
 */
export const SslLabsSection = () => (
	<div className={ styles.grid }>
		<div className={ styles.main }>
			<div className={ styles.pair }>
				<div className={ styles.cell }>
					<SslHealthCard />
				</div>
				<div className={ styles.cell }>
					<CurrentCertificateCard />
				</div>
			</div>
			<div className={ classNames( styles.cell, styles.issues ) }>
				<SslIssuesCard />
			</div>
		</div>
		<div className={ classNames( styles.cell, styles.checks ) }>
			<SecurityChecksCard />
		</div>
	</div>
);
