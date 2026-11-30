import classNames from 'classnames';
import { __ } from 'lib/i18n';
import {
	CheckLucideIcon,
	FilesLucideIcon,
	RefreshCwLucideIcon,
} from 'assets/icons';
import { Button } from 'components/Button';
import { Checkbox } from 'components/Checkbox';
import { IconButton } from 'components/IconButton';
import { Slider } from 'components/Slider';
import { TextInput } from 'components/TextInput';
import { ToolPanel } from '../../components/ToolPanel';
import { boardStroke } from '../../lib/iconStroke';
import { usePasswordGeneratorPanel } from './hooks/usePasswordGeneratorPanel';
import styles from './styles.module.css';
import { PANELS, panelId } from '../panelKeys';

const ICON = { size: 20, strokeWidth: boardStroke( 20 ) };

const LEVEL_CLASS = {
	very_weak: styles.veryWeak,
	weak: styles.weak,
	fair: styles.fair,
	strong: styles.strong,
};

// Looked up, never chosen by a ternary between two `__()` calls.
const COPY_LABEL = {
	idle: __( 'Copy password' ),
	copied: __( 'Copied' ),
};

const OPTIONS = [
	{ key: 'upper', label: __( 'Uppercase (A–Z)' ) },
	{ key: 'lower', label: __( 'Lowercase (a–z)' ) },
	{ key: 'numbers', label: __( 'Numbers (0–9)' ) },
	{ key: 'symbols', label: __( 'Symbols (!@#$)' ) },
];

/**
 * Password Generator (Tools design): a floating panel opened from the page
 * header — check a typed password's strength, or generate a new one.
 *
 * @param {Object} props
 * @param {Object} props.panel `ToolPanel` placement props
 */
export const PasswordGeneratorPanel = ( { panel } ) => {
	const {
		password,
		setPassword,
		level,
		filled,
		segments,
		strengthText,
		options,
		lengthLimits,
		setLength,
		toggle,
		generate,
		copied,
		handleCopy,
	} = usePasswordGeneratorPanel();

	return (
		<ToolPanel
			id={ panelId( PANELS.PASSWORD ) }
			title={ __( 'Password Generator' ) }
			subtitle={ __(
				'Check the strength of a password or generate a new one'
			) }
			{ ...panel }
		>
			<div className={ styles.section }>
				<div className={ styles.field }>
					<TextInput
						size="lg"
						value={ password }
						onChange={ setPassword }
						ariaLabel={ __( 'Password' ) }
						notCredential
						spellCheck={ false }
					/>
					{ /* Not the shared CopyButton: that one draws another glyph
					     and keeps its own copied state, so it would not match
					     the board or agree with the footer's Copy button. */ }
					<IconButton
						label={ COPY_LABEL[ copied ? 'copied' : 'idle' ] }
						onClick={ handleCopy }
						className={ styles.copy }
					>
						{ copied ? (
							<CheckLucideIcon { ...ICON } />
						) : (
							<FilesLucideIcon { ...ICON } />
						) }
					</IconButton>
				</div>
				<div className={ styles.meter } aria-hidden="true">
					{ Array.from( { length: segments }, ( _, i ) => (
						<span
							key={ i }
							className={ classNames(
								styles.segment,
								i < filled && LEVEL_CLASS[ level ]
							) }
						/>
					) ) }
				</div>
				<p
					className={ classNames(
						styles.strength,
						LEVEL_CLASS[ level ]
					) }
					aria-live="polite"
				>
					{ strengthText }
				</p>
			</div>

			<div className={ styles.section }>
				<div className={ styles.lengthRow }>
					<label
						className={ styles.lengthLabel }
						htmlFor="tm-pw-length"
					>
						{ __( 'Length' ) }
					</label>
					<output
						className={ styles.lengthValue }
						htmlFor="tm-pw-length"
					>
						{ options.length }
					</output>
				</div>
				<div className={ styles.sliderBox }>
					<Slider
						id="tm-pw-length"
						min={ lengthLimits.min }
						max={ lengthLimits.max }
						value={ options.length }
						onChange={ setLength }
					/>
				</div>
			</div>

			<div className={ styles.options }>
				<div className={ styles.optionGrid }>
					{ OPTIONS.map( ( option ) => (
						<label
							key={ option.key }
							className={ styles.option }
							htmlFor={ `tm-pw-${ option.key }` }
						>
							<Checkbox
								solid
								id={ `tm-pw-${ option.key }` }
								checked={ options[ option.key ] }
								onChange={ () => toggle( option.key ) }
							/>
							{ option.label }
						</label>
					) ) }
				</div>
				<label className={ styles.option } htmlFor="tm-pw-ambiguous">
					<Checkbox
						solid
						id="tm-pw-ambiguous"
						checked={ options.excludeAmbiguous }
						onChange={ () => toggle( 'excludeAmbiguous' ) }
					/>
					{ __( 'Exclude easily confused characters (0/O, l/1)' ) }
				</label>
			</div>

			<div className={ styles.footer }>
				<Button
					variant="secondary"
					size="lg"
					icon={ <RefreshCwLucideIcon { ...ICON } /> }
					onClick={ generate }
					className={ styles.action }
				>
					{ __( 'Generate new' ) }
				</Button>
				<Button
					size="lg"
					icon={ <FilesLucideIcon { ...ICON } /> }
					onClick={ handleCopy }
					disabled={ ! password }
					className={ styles.action }
				>
					{ COPY_LABEL[ copied ? 'copied' : 'idle' ] }
				</Button>
			</div>
		</ToolPanel>
	);
};
