import { PageCard } from 'components/PageCard';
import {
	ActivityIcon,
	BotLucideIcon,
	GlobeLucideIcon,
	ScanTextIcon,
	SearchLucideIcon,
	ShieldCheckIcon,
} from 'assets/icons';
import { __ } from 'lib/i18n';
import styles from './styles.module.css';

// What Durabl brings, under the payment form (Figma 13258:129339).
const FEATURES = [
	{
		icon: ShieldCheckIcon,
		title: __( 'AI WAF & Edge Protection' ),
		text: __( 'Advanced request filtering and DDoS mitigation' ),
	},
	{
		icon: SearchLucideIcon,
		title: __( 'Deep File Inspection' ),
		text: __(
			'Comprehensive investigation of suspicious and compromised files'
		),
	},
	{
		icon: ScanTextIcon,
		title: __( 'Automated Security Scans' ),
		text: __( 'Automatic malware scans and AI-powered analysis' ),
	},
	{
		icon: ActivityIcon,
		title: __( 'Live Threat Intelligence' ),
		text: __(
			'Domain and IP reputation checks and vulnerability intelligence'
		),
	},
	{
		icon: BotLucideIcon,
		title: __( 'AI Bot Detection' ),
		text: __( 'Identify and control automated traffic' ),
	},
	{
		icon: GlobeLucideIcon,
		title: __( 'CDN & Performance' ),
		text: __( 'Global content delivery, edge caching and SSL' ),
	},
];

/**
 * The checkout's feature grid (Figma 13258:129339): two columns of what Durabl
 * brings, each an accent glyph in its tinted disc over a title and a line.
 */
export const CheckoutFeatures = () => (
	<PageCard padding="none" rounded contentClassName={ styles.grid }>
		{ FEATURES.map( ( { icon: Icon, title, text } ) => (
			<div key={ title } className={ styles.item }>
				<span className={ styles.disc } aria-hidden="true">
					<Icon size={ 20 } />
				</span>
				<div className={ styles.text }>
					<b>{ title }</b>
					<span>{ text }</span>
				</div>
			</div>
		) ) }
	</PageCard>
);
