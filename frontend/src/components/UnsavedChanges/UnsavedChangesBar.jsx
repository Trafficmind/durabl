import classNames from 'classnames';
import { useId } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { useUnsavedChanges } from './unsavedChanges';
import styles from './styles.module.css';

const SAVE_LABEL = {
	idle: __( 'Save changes' ),
	saving: __( 'Saving…' ),
};

/**
 * The "Unsaved changes" bar as drawn (Figma 11314:247218): its title, Discard
 * and Save changes, pinned to the bottom of the screen. The caller decides when
 * it shows and what its buttons do: `UnsavedChangesBar` over the page's
 * registered forms, Login Security → Settings over its own draft.
 *
 * @param {Object}   props
 * @param {string}   [props.className]    the page's own spacing around the bar
 * @param {boolean}  [props.saving]       a save is in flight
 * @param {boolean}  [props.saveDisabled] the draft may not be sent yet
 * @param {Function} props.onSave         Save changes
 * @param {Function} props.onDiscard      Discard
 */
export const UnsavedChangesBarView = ( {
	className,
	saving = false,
	saveDisabled = false,
	onSave,
	onDiscard,
} ) => {
	const titleId = useId();

	return (
		<div
			className={ classNames( styles.bar, className ) }
			role="region"
			aria-labelledby={ titleId }
		>
			<span id={ titleId } className={ styles.title }>
				{ __( 'You have unsaved changes' ) }
			</span>
			<span className={ styles.actions }>
				{ /* The button set's m: Discard neutral outline, Save changes
				     accent main. */ }
				<Button
					variant="secondary"
					size="lg"
					className={ styles.action }
					onClick={ onDiscard }
					disabled={ saving }
				>
					{ __( 'Discard' ) }
				</Button>
				<Button
					size="lg"
					className={ styles.action }
					onClick={ onSave }
					loading={ saving }
					disabled={ saveDisabled }
				>
					{ SAVE_LABEL[ saving ? 'saving' : 'idle' ] }
				</Button>
			</span>
		</div>
	);
};

/**
 * The page's "Unsaved changes" bar: shown while any form on the page holds an
 * edit that is not saved, with Discard and Save changes for all of them.
 *
 * @param {Object} props
 * @param {string} [props.className] the page's own spacing around the bar
 */
export const UnsavedChangesBar = ( { className } = {} ) => {
	const { visible, saving, save, discard } = useUnsavedChanges();

	if ( ! visible ) {
		return null;
	}

	return (
		<UnsavedChangesBarView
			className={ className }
			saving={ saving }
			onSave={ save }
			onDiscard={ discard }
		/>
	);
};
