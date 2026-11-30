import { __ } from 'lib/i18n';

import { MapPinIcon, GlobeIcon, BadgeCheckOutlineIcon } from 'assets/icons';
import { RankedBarList } from 'components/RankedBarList';
import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useDnsTrafficBreakdown } from './hooks/useDnsTrafficBreakdown';

import styles from './styles.module.css';

// Figma 3271:15556: 18px glyphs with a 1.3px stroke. The stroke is given in
// each glyph's own units: lucide's 24-unit box for the pin and the badge
// (1.3 × 24 / 18), the globe's 18-unit one as it is.
const ICONS = {
	transport: { Icon: MapPinIcon, stroke: 1.73 },
	ip: { Icon: GlobeIcon, stroke: 1.3 },
	response: { Icon: BadgeCheckOutlineIcon, stroke: 1.73 },
};

/**
 * One category of the breakdown: a bordered tile (not a card in the card) with
 * its total over the shared ranked bars.
 *
 * @param {Object}  props
 * @param {string}  props.iconKey     key of {@link ICONS}
 * @param {string}  props.label
 * @param {string}  props.total       formatted category total
 * @param {Array}   props.items       `{ label, value, valueText }[]`
 * @param {boolean} props.unavailable the analytics read failed
 */
const BreakdownTile = ( { iconKey, label, total, items, unavailable } ) => {
	const { Icon, stroke } = ICONS[ iconKey ] ?? ICONS.ip;

	return (
		<section className={ styles.tile }>
			<div className={ styles.tileHeader }>
				<div className={ styles.labelRow }>
					<span className={ styles.iconBox }>
						<Icon size={ 18 } strokeWidth={ stroke } />
					</span>
					<TruncatedLabel
						bare
						className={ styles.label }
						text={ label }
					/>
				</div>
				<span className={ styles.value }>{ total }</span>
			</div>
			<RankedBarList
				items={ items }
				emptyState={
					<NoData
						label={ __( 'No DNS traffic yet' ) }
						unavailable={ unavailable }
					/>
				}
			/>
		</section>
	);
};

const DnsTrafficBreakdown = ( {
	transportProtocol,
	ipVersion,
	responseCode,
	unavailable,
} ) => {
	const sections = useDnsTrafficBreakdown( {
		transportProtocol,
		ipVersion,
		responseCode,
	} );

	return (
		<PageCard
			unavailable={ unavailable }
			title={ __( 'Traffic breakdown' ) }
			subtitle={ __(
				'Break down DNS queries by protocol, IP version and response code'
			) }
			titleContainerClassName={ styles.titleBlock }
			// The tiles sit 16px under the heading, no line between (Figma).
			divided={ false }
			contentClassName={ styles.row }
		>
			{ sections.map( ( section ) => (
				<BreakdownTile
					key={ section.key }
					iconKey={ section.key }
					label={ section.label }
					total={ section.total }
					items={ section.items }
					unavailable={ unavailable }
				/>
			) ) }
		</PageCard>
	);
};

export default DnsTrafficBreakdown;
