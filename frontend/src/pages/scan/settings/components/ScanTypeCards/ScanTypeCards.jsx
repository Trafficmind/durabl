import { __ } from 'lib/i18n';
import {
	LeafIcon,
	ShieldCheckIcon,
	ShieldHalfIcon,
	SlidersHorizontalIcon,
} from 'assets/icons';
import styles from '../../settings.module.css';

// Figma draws the 18px glyphs at a 1.3px stroke. The Lucide icons sit on a
// 24-unit grid, ShieldCheckIcon on an 18-unit one.
const LUCIDE_STROKE = ( 1.3 * 24 ) / 18;

// Order + copy per Figma 3997:23424 (Limited, High Sensitivity, Standard, Custom).
// Each preset carries its glyph, its stroke and the tone class for the icon badge.
const PRESETS = [
	{
		id: 'limited',
		title: __( 'Limited Scan' ),
		desc: __( 'Designed for sites with limited server resources' ),
		Icon: LeafIcon,
		stroke: LUCIDE_STROKE,
		tone: 'typeIconLimited',
	},
	{
		id: 'high',
		title: __( 'High Sensitivity' ),
		desc: __( 'Uses more thorough checks to detect suspicious content' ),
		Icon: ShieldCheckIcon,
		stroke: 1.3,
		tone: 'typeIconHigh',
	},
	{
		id: 'standard',
		title: __( 'Standard Scan' ),
		desc: __( 'Recommended scanning for most WordPress sites' ),
		Icon: ShieldHalfIcon,
		stroke: LUCIDE_STROKE,
		tone: 'typeIconStandard',
	},
	{
		id: 'custom',
		title: __( 'Custom Scan' ),
		desc: __( 'Choose the scan checks and detection settings' ),
		Icon: SlidersHorizontalIcon,
		stroke: LUCIDE_STROKE,
		tone: 'typeIconCustom',
	},
];

export const ScanTypeCards = ( { preset, onPresetChange } ) => (
	<div className={ styles.typeGrid }>
		{ PRESETS.map( ( { id, title, desc, Icon, stroke, tone } ) => {
			const active = preset === id;
			// `custom` is a derived state (auto-selected once checks are
			// customized), not a user-pickable preset — display only.
			const isCustom = id === 'custom';
			return (
				<button
					type="button"
					key={ id }
					className={ `${ styles.typeCard } ${
						active ? styles.typeCardActive : ''
					}` }
					disabled={ isCustom }
					onClick={ () => ! isCustom && onPresetChange( id ) }
				>
					<span
						className={ `${ styles.typeIcon } ${ styles[ tone ] }` }
					>
						<Icon size={ 18 } strokeWidth={ stroke } />
					</span>
					<span className={ styles.typeText }>
						<span className={ styles.typeTitle }>{ title }</span>
						<span className={ styles.typeDesc }>{ desc }</span>
					</span>
				</button>
			);
		} ) }
	</div>
);
