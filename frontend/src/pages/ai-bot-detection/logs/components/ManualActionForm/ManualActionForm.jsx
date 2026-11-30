import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Select } from 'components/Select';
import { FieldBubble } from 'components/FieldBubble';
import {
	ACTION_TYPE_OPTIONS,
	DURATION_OPTIONS,
} from '../../../settings/constants';
import s from './styles.module.css';

/**
 * Add Manual Action fields — the body of a `PageModal`, which owns the
 * title/subtitle header and the Cancel/Create footer.
 *
 * The action is always created for the currently bound domain, so there is no
 * domain field — the hook takes it from `useBotDetectionDomainApi()` on submit.
 *
 * @param {Object}   root0                 draft state and handlers
 * @param {Object}   root0.manualAction    `{ ip, action, duration }` draft
 * @param {Function} root0.setManualAction updater for the draft
 * @param {?string}  root0.ipError         validation/create error: the IP field's red
 *                                         frame and the bubble under it (Figma's
 *                                         field error, 8684:75509)
 * @param {Object}   root0.ipFieldRef      the IP field's box, which a refused
 *                                         create focuses
 */
const ManualActionForm = ( {
	manualAction,
	setManualAction,
	ipError,
	ipFieldRef,
} ) => {
	const setField = ( key, value ) =>
		setManualAction( ( prev ) => ( { ...prev, [ key ]: value } ) );

	return (
		<div className={ s.fields }>
			<div className={ classNames( s.field, s.fieldText ) }>
				<label className={ s.label } htmlFor="manual-action-ip">
					{ __( 'IP Address / CIDR' ) }
				</label>
				<div ref={ ipFieldRef } className={ s.inputBox }>
					<input
						id="manual-action-ip"
						type="text"
						className={ classNames( s.input, {
							[ s.inputError ]: !! ipError,
						} ) }
						placeholder={ __(
							'e.g. 185.220.101.24 or 192.168.0.0/24'
						) }
						value={ manualAction.ip }
						onChange={ ( e ) => setField( 'ip', e.target.value ) }
						aria-invalid={ !! ipError }
						aria-describedby={
							ipError ? 'manual-action-ip-error' : undefined
						}
					/>
					{ ipError && (
						<FieldBubble id="manual-action-ip-error" stack>
							{ ipError }
						</FieldBubble>
					) }
				</div>
			</div>

			<div className={ s.field }>
				<span id="manual-action-type" className={ s.label }>
					{ __( 'Action' ) }
				</span>
				<Select
					size="lg"
					ariaLabelledBy="manual-action-type"
					options={ ACTION_TYPE_OPTIONS }
					value={ manualAction.action }
					onChange={ ( v ) => setField( 'action', v ) }
				/>
			</div>

			<div className={ s.field }>
				<span id="manual-action-duration" className={ s.label }>
					{ __( 'Duration' ) }
				</span>
				<Select
					size="lg"
					ariaLabelledBy="manual-action-duration"
					options={ DURATION_OPTIONS }
					value={ manualAction.duration }
					onChange={ ( v ) => setField( 'duration', v ) }
				/>
			</div>
		</div>
	);
};

export default ManualActionForm;
