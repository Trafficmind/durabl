import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import s from './styles.module.css';

/**
 * Shared Cancel/Save action bar used by every settings-style panel (Crawl
 * Control > Settings, AI Bot Detection > Scoring Rule / Modules). Cancel and
 * Save take their own disabled flags since a panel may allow discarding
 * changes even when the draft itself isn't currently valid to save.
 *
 * When `error` is set, Save is swapped for Retry (calling `onRetry`) and the
 * message renders to the left of the buttons. The buttons are the shared
 * `Button` at the button set's s (Figma 9371:111731 / 9371:111732: 36px, a
 * 15/16 label 12px from the edges, Cancel neutral outline and Save accent
 * main, 12px apart).
 *
 * @param {Object}   root0
 * @param {boolean}  root0.cancelDisabled
 * @param {boolean}  root0.saveDisabled   ignored while `error` is set (Retry has no disabled state)
 * @param {boolean}  [root0.isSaving]
 * @param {Function} root0.onSave
 * @param {Function} root0.onCancel
 * @param {string}   [root0.error]
 * @param {Function} [root0.onRetry]      required when `error` is set
 * @param {string}   [root0.saveLabel]    custom Save label (e.g. "Save changes"); default "Save"
 * @param {string}   [root0.className]    extra class on the row (e.g. divider/margin overrides)
 */
export const SaveCancelButtons = ( {
	cancelDisabled,
	saveDisabled,
	isSaving = false,
	onSave,
	onCancel,
	error,
	onRetry,
	saveLabel,
	className = '',
} ) => (
	<div className={ `${ s.footer } ${ className }` }>
		{ error && <p className={ s.errorText }>{ error }</p> }
		<Button
			variant="secondary"
			onClick={ onCancel }
			disabled={ cancelDisabled }
		>
			{ __( 'Cancel' ) }
		</Button>
		{ error ? (
			<Button onClick={ onRetry }>{ __( 'Retry' ) }</Button>
		) : (
			<Button onClick={ onSave } disabled={ saveDisabled }>
				{ isSaving ? __( 'Saving…' ) : saveLabel || __( 'Save' ) }
			</Button>
		) }
	</div>
);
