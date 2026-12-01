import { __ } from 'lib/i18n';

import {
	NumberStepperField,
	SettingsCheckbox,
	TextAreaField,
} from '../SettingsControls';
import { UPLOAD_CHECK_ANCHOR, UPLOAD_CHECK_LABEL } from '../../uploadCheck';

import styles from '../../settings.module.css';

// `ScanAdvanced::MAX_RESUME_ATTEMPTS` and `DEFAULT_MAX_RESUME_ATTEMPTS`; 0 turns
// the resume off.
const MAX_RESUME_ATTEMPTS = 5;
const DEFAULT_RESUME_ATTEMPTS = 2;

const patternsToText = ( patterns ) =>
	Array.isArray( patterns ) ? patterns.join( '\n' ) : '';

const textToPatterns = ( text ) =>
	text
		.split( '\n' )
		.map( ( line ) => line.trim() )
		.filter( Boolean );

/**
 * The last section of the scan-options card (Figma 3997:23904): the switches,
 * ruled off from the fields under them.
 *
 * @param {Object}   props
 * @param {Object}   props.advanced        the Advanced section of the draft.
 * @param {Function} props.onChange        receives the whole next section.
 * @param {boolean}  props.remoteAvailable whether remote analysis can run.
 * @param {Object}   props.uploadCheck     `{ checked, unknown, warning, disabled,
 *                                         onChange }` — the upload check, saved
 *                                         through its own route
 *                                         (`useScanSettingsPage`).
 * @param {boolean}  [props.locked]        a scan is running: every row but the
 *                                         upload check is inert.
 * @param {?Object}  [props.refusal]       `{ field, lines }`: the list the server
 *                                         refused on the last save, and the lines
 *                                         it named (signatures only).
 */
export const AdvancedCard = ( {
	advanced,
	onChange,
	remoteAvailable,
	uploadCheck,
	locked = false,
	refusal = null,
} ) => (
	<div className={ styles.section }>
		<h3 className={ styles.sectionTitle }>
			{ __( 'Advanced Scan Options' ) }
		</h3>
		<div className={ styles.checkGroup }>
			<SettingsCheckbox
				className={ locked ? styles.locked : '' }
				id="tm-adv-force-ipv4"
				label={ __( 'Use IPv4 addresses only' ) }
				checked={ !! advanced.force_ipv4_start }
				onChange={ ( checked ) =>
					onChange( { ...advanced, force_ipv4_start: checked } )
				}
			/>
			<SettingsCheckbox
				className={ locked ? styles.locked : '' }
				id="tm-adv-incremental"
				label={ __( 'Monitor changes to files between scans' ) }
				checked={ !! advanced.incremental_monitoring }
				onChange={ ( checked ) =>
					onChange( { ...advanced, incremental_monitoring: checked } )
				}
			/>
			<SettingsCheckbox
				className={ locked ? styles.locked : '' }
				id="tm-adv-incremental-remote"
				label={ __( 'Send changed files for remote malware analysis' ) }
				disabled={
					! advanced.incremental_monitoring || ! remoteAvailable
				}
				checked={ !! advanced.incremental_remote_analysis }
				onChange={ ( checked ) =>
					onChange( {
						...advanced,
						incremental_remote_analysis: checked,
					} )
				}
			/>
			<div
				id={ UPLOAD_CHECK_ANCHOR }
				ref={ uploadCheck.landingRef }
				className={ `${ styles.uploadCheckTarget } ${
					uploadCheck.landed ? styles.uploadCheckLanded : ''
				}` }
			>
				<SettingsCheckbox
					id="tm-adv-upload-check"
					label={ UPLOAD_CHECK_LABEL }
					checked={ uploadCheck.checked }
					unknown={ uploadCheck.unknown }
					disabled={ uploadCheck.disabled }
					warning={ uploadCheck.warning }
					onChange={ uploadCheck.onChange }
				/>
			</div>
		</div>

		<div
			className={ `${ styles.fieldList } ${
				locked ? styles.locked : ''
			}` }
			aria-disabled={ locked }
		>
			<TextAreaField
				id="tm-adv-exclude"
				label={ __( 'Excluded file patterns' ) }
				placeholder={ __( 'One pattern per line' ) }
				value={ patternsToText( advanced.exclude_patterns ) }
				invalid={ 'exclude_patterns' === refusal?.field }
				onChange={ ( text ) =>
					onChange( {
						...advanced,
						exclude_patterns: textToPatterns( text ),
					} )
				}
			/>
			<TextAreaField
				id="tm-adv-signatures"
				label={ __( 'Additional malware signatures' ) }
				placeholder={ __( 'One signature per line' ) }
				value={ advanced.signatures ?? '' }
				invalid={ 'signatures' === refusal?.field }
				errors={
					'signatures' === refusal?.field ? refusal.lines : null
				}
				onChange={ ( text ) =>
					onChange( { ...advanced, signatures: text } )
				}
			/>
			<NumberStepperField
				id="tm-adv-resume-attempts"
				label={ __( 'Scan stage retry attempts' ) }
				value={
					advanced.max_resume_attempts ?? DEFAULT_RESUME_ATTEMPTS
				}
				min={ 0 }
				max={ MAX_RESUME_ATTEMPTS }
				onChange={ ( value ) =>
					onChange( {
						...advanced,
						max_resume_attempts:
							value === ''
								? DEFAULT_RESUME_ATTEMPTS
								: Math.min(
										MAX_RESUME_ATTEMPTS,
										Math.max( 0, Number( value ) )
								  ),
					} )
				}
			/>
			<NumberStepperField
				id="tm-adv-admin-threshold"
				label={ __( 'Administrator account threshold' ) }
				value={ advanced.admin_count_alert_limit ?? 5 }
				min={ 1 }
				max={ 100 }
				onChange={ ( value ) =>
					onChange( {
						...advanced,
						admin_count_alert_limit:
							value === '' ? 5 : Math.max( 1, Number( value ) ),
					} )
				}
			/>
		</div>
	</div>
);
