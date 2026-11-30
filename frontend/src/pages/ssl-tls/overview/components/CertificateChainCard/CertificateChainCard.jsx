import { __, _n, sprintf } from 'lib/i18n';

import { Badge, BadgeTones } from 'components/Badge';
import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import {
	ChevronDownIcon,
	GlobeIcon,
	LinkLucideIcon,
	ShieldCheckIcon,
} from 'assets/icons';
import { TruncatedLabel } from 'components/TruncatedLabel';
import {
	ChainRole,
	useCertificateChainCard,
} from './hooks/useCertificateChainCard';

import styles from './certificate-chain-card.module.css';

// Figma 10696:235618 draws every glyph with a 1.3px line at 20px. The globe and
// the shield are drawn on an 18-unit box and the lucide link on a 24-unit one,
// so each takes the width that renders 1.3px.
const ROLE_ICONS = {
	[ ChainRole.LEAF ]: { Icon: GlobeIcon, strokeWidth: 1.17 },
	[ ChainRole.INTERMEDIATE ]: { Icon: LinkLucideIcon, strokeWidth: 1.56 },
	[ ChainRole.ROOT ]: { Icon: ShieldCheckIcon, strokeWidth: 1.17 },
};

const ChainEntry = ( { cert } ) => {
	const { Icon, strokeWidth } = ROLE_ICONS[ cert.role ];

	return (
		<li className={ styles.entry }>
			<span className={ styles.lead }>
				<span className={ styles.marker } aria-hidden="true">
					<Icon size={ 20 } strokeWidth={ strokeWidth } />
				</span>
				<span className={ styles.details }>
					<span className={ styles.heading }>
						<span className={ styles.subject }>
							{ cert.subject }
						</span>
						<span className={ styles.role }>
							{ cert.roleLabel }
						</span>
					</span>
					{ cert.meta && (
						<TruncatedLabel
							bare
							className={ styles.meta }
							text={ cert.meta }
						/>
					) }
				</span>
			</span>
			{ cert.expires && (
				<span className={ styles.expires }>
					<span className={ styles.srOnly }>
						{ __( 'Expires' ) }{ ' ' }
					</span>
					{ cert.expires }
				</span>
			) }
		</li>
	);
};

/**
 * The certificate chain a browser builds for this site, from the served
 * certificate to the trusted root, as the last SSL Labs assessment saw it.
 * Before the first report it shows the chain's tiles with no subjects and no
 * status pill.
 */
export const CertificateChainCard = () => {
	const {
		hasReport,
		unavailable,
		isLoading,
		showsNoData,
		chainOk,
		head,
		hiddenCount,
		tail,
		showFullChain,
	} = useCertificateChainCard();

	return (
		<PageCard
			className={ styles.card }
			headClassName={ styles.head }
			titleContainerClassName={ styles.titles }
			subtitleClassName={ styles.subtitle }
			contentClassName={ styles.body }
			title={ __( 'Certificates' ) }
			subtitle={ __( 'Certificate chain served to visitors' ) }
			actions={
				hasReport &&
				( chainOk ? (
					<Badge
						tone={ BadgeTones.SUCCESS_SURFACE }
						className={ styles.pill }
					>
						{ __( 'No chain issues' ) }
					</Badge>
				) : (
					<Badge
						tone={ BadgeTones.CAUTION_SURFACE }
						className={ styles.pill }
					>
						{ __( 'Chain issues found' ) }
					</Badge>
				) )
			}
			unavailable={ unavailable }
			hasData={ hasReport }
		>
			{ showsNoData && (
				<NoData
					isLoading={ isLoading }
					unavailable={ unavailable }
					unavailableText={ __(
						'The SSL security test report is currently unavailable'
					) }
				/>
			) }
			{ ! showsNoData && (
				<ol className={ styles.chain }>
					{ head.map( ( cert ) => (
						<ChainEntry key={ cert.id } cert={ cert } />
					) ) }
					{ hiddenCount > 0 && (
						<li
							className={ `${ styles.entry } ${ styles.folded }` }
						>
							<span className={ styles.lead }>
								<span
									className={ styles.more }
								>{ `+${ hiddenCount }` }</span>
								<span className={ styles.details }>
									<TruncatedLabel
										bare
										className={ styles.meta }
										text={ sprintf(
											/* translators: %d: number of intermediate certificates left out of the list */
											_n(
												'%d more intermediate',
												'%d more intermediate',
												hiddenCount
											),
											hiddenCount
										) }
									/>
								</span>
							</span>
							<button
								type="button"
								className={ styles.showAll }
								onClick={ showFullChain }
							>
								{ __( 'Show all' ) }
								<ChevronDownIcon
									size={ 16 }
									strokeWidth={ 1.95 }
									aria-hidden="true"
								/>
							</button>
						</li>
					) }
					{ tail.map( ( cert ) => (
						<ChainEntry key={ cert.id } cert={ cert } />
					) ) }
				</ol>
			) }
		</PageCard>
	);
};
