import { __ } from 'lib/i18n';

import { NumberStepperField, SettingsCheckbox } from '../SettingsControls';

import styles from '../../settings.module.css';

// Figma 3997:23860 — concise labels over the number boxes: the two timeouts side
// by side, the memory limit under them. Each maps to a ScanPerformance key (see
// Scanner/Settings/CLAUDE.md).
const TIMEOUT_FIELDS = [
	{ key: 'max_duration_sec', label: __( 'Scan timeout' ), fallback: 0 },
	{
		key: 'stage_max_exec_sec',
		label: __( 'Time limit per scan stage' ),
		fallback: 0,
	},
];

const MEMORY_FIELD = {
	key: 'memory_mb',
	label: __( 'Memory limit' ),
	fallback: 256,
};

/**
 * A section of the scan-options card, ruled off from Advanced Scan Options below.
 *
 * @param {Object}   props
 * @param {Object}   props.performance the Performance section of the draft.
 * @param {Function} props.onChange    receives the whole next section.
 * @param {boolean}  [props.locked]    a scan is running: the section is inert.
 */
export const PerformanceCard = ( {
	performance,
	onChange,
	locked = false,
} ) => {
	const update = ( key, value ) =>
		onChange( {
			...performance,
			[ key ]: value === '' ? 0 : Number( value ),
		} );

	const renderField = ( { key, label, fallback } ) => (
		<NumberStepperField
			key={ key }
			id={ `tm-perf-${ key }` }
			label={ label }
			value={ performance[ key ] ?? fallback }
			onChange={ ( value ) => update( key, value ) }
		/>
	);

	return (
		<div
			className={ `${ styles.section } ${ styles.sectionRuled } ${
				locked ? styles.locked : ''
			}` }
			aria-disabled={ locked }
		>
			<h3 className={ styles.sectionTitle }>
				{ __( 'Performance Options' ) }
			</h3>
			<div className={ styles.fieldList }>
				<div className={ styles.fieldRow }>
					{ TIMEOUT_FIELDS.map( renderField ) }
				</div>
				{ renderField( MEMORY_FIELD ) }
				<SettingsCheckbox
					id="tm-perf-low-resource"
					label={ __( 'Low-resource scan mode' ) }
					checked={ !! performance.low_resource }
					onChange={ ( checked ) =>
						onChange( { ...performance, low_resource: checked } )
					}
				/>
			</div>
		</div>
	);
};
