import classNames from 'classnames';
import { useId } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';
import { RotateCcwIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { Checkbox } from 'components/Checkbox';
import { FieldBubble } from 'components/FieldBubble';
import { Note } from 'components/Note';
import { Select } from 'components/Select';
import TagInput from 'components/TagInput';
import { Toggle } from 'components/Toggle';
import { TextInput } from 'components/TextInput';
import { FieldErrors, FieldKinds } from '../../headerKinds';
import { CSP_MAX_SOURCE_LENGTH, CSP_MAX_SOURCES } from '../../policies/csp';
import { invalidSources } from '../../securityHeaders';
import {
	keepWordsUnselected,
	rowClickHandler,
} from '../../../../../lib/rowClick';
import { useHeaderPolicy } from './hooks/useHeaderPolicy';
import styles from './styles.module.css';

const ERROR_TEXT = {
	[ FieldErrors.REQUIRED ]: __( 'Enter a value or clear the checkbox' ),
	[ FieldErrors.ORIGIN ]: sprintf(
		/* translators: 1: an example origin, 2: an example origin with a wildcard. */
		__(
			'Use * or full origins such as %1$s, separated by spaces. A wildcard inside an origin, such as %2$s, is not supported.'
		),
		'https://example.com',
		'https://*.example.com'
	),
	[ FieldErrors.SECONDS ]: __( 'Enter a whole number of seconds' ),
	[ FieldErrors.SEPARATOR ]: __(
		'Separate values with spaces, not commas or semicolons'
	),
	[ FieldErrors.HEADER_NAME ]: __(
		'Use header names only, such as Content-Type, separated by spaces or commas'
	),
	[ FieldErrors.CHARACTER ]: __(
		'Use plain ASCII characters only. Enter an internationalized domain name in its punycode form.'
	),
	[ FieldErrors.CREDENTIALS_WILDCARD ]: __(
		'Browsers refuse * while credentials are allowed. List the origins instead.'
	),
	[ FieldErrors.CHOICE ]: __(
		'This value is not supported. Choose one from the list, or reset the card to its defaults.'
	),
	[ FieldErrors.UNSAFE_REFERRER ]: __(
		'This policy sends full page addresses to other sites. Choose another one.'
	),
	[ FieldErrors.SYNTAX ]: sprintf(
		/* translators: 1: and 2: example Permissions-Policy entries, kept verbatim. */
		__( 'Use items such as %1$s or %2$s, separated by commas' ),
		'camera=()',
		'geolocation=(self "https://example.com")'
	),
	[ FieldErrors.PRELOAD_REQUIREMENTS ]: __(
		'Preloading needs includeSubDomains and a max-age of at least 1 year'
	),
	[ FieldErrors.DUPLICATE_FEATURE ]: __(
		'This feature has its own row or is listed twice'
	),
	[ FieldErrors.NONE_COMBINED ]: __(
		"'none' cannot be combined with other sources"
	),
	[ FieldErrors.TOO_MANY ]: sprintf(
		/* translators: %d: the most sources a CSP directive holds. */
		_n(
			'A directive holds at most %d source',
			'A directive holds at most %d sources',
			CSP_MAX_SOURCES
		),
		CSP_MAX_SOURCES
	),
	[ FieldErrors.UNQUOTED_KEYWORD ]: sprintf(
		/* translators: %s: a CSP keyword in single quotes, kept verbatim. */
		__( 'Put this keyword in single quotes, for example %s' ),
		"'self'"
	),
	[ FieldErrors.ANCESTOR_SOURCE ]: sprintf(
		/* translators: 1: an example origin, 2: an example origin with a wildcard. */
		__( 'Enter an origin such as %1$s or %2$s' ),
		'https://example.com',
		'https://*.example.com'
	),
	[ FieldErrors.TOO_LONG ]: sprintf(
		/* translators: %d: the most characters a CSP source holds. */
		_n(
			'A source can be at most %d character long',
			'A source can be at most %d characters long',
			CSP_MAX_SOURCE_LENGTH
		),
		CSP_MAX_SOURCE_LENGTH
	),
};

// The caution a ticked `FLAG` row shows under its description, which its tick
// points at.
const cautionId = ( field ) => `tm-header-${ field.key }-caution`;
const cautioned = ( field, entry ) =>
	FieldKinds.FLAG === field.kind && Boolean( entry?.send && field.caution );

// A row that always sends one value (`FIXED`) has no list to choose from:
// ticking it again puts that value back.
const FIXED_CHOICE_TEXT = __(
	'This value is not supported. Untick the header and tick it again to send the supported value, or reset the card to its defaults.'
);

// What a row's error says: a fixed row's refused value has its own text.
const errorText = ( field, error ) =>
	FieldKinds.FIXED === field.kind && FieldErrors.CHOICE === error
		? FIXED_CHOICE_TEXT
		: ERROR_TEXT[ error ];

// What a select shows while its value is not one of its choices; a row may
// name its own (`placeholder`).
const SELECT_PLACEHOLDER = __( 'Choose a value' );

// A choice as the menu lists it: what it means, the value sent under it
// unless the row shows the meaning alone (`labelOnly`).
const choiceOptions = ( options, labelOnly ) =>
	options.map( ( option ) => ( {
		value: option.value,
		label: option.label,
		description: labelOnly ? undefined : option.value,
	} ) );

// The chosen choice in the trigger: both on one line, which the select ends
// with an ellipsis when it is too long. Nothing for a value not offered, so
// the placeholder shows.
const chosenChoice = ( options, value ) => {
	const option = options.find( ( choice ) => choice.value === value );
	return option ? (
		<span>
			{ option.label }
			<span className={ styles.optionValue }>{ option.value }</span>
		</span>
	) : undefined;
};

const FieldControl = ( {
	field,
	entry,
	hint,
	invalid,
	errorId,
	bubble,
	disabled,
	onChange,
	onToggleChoice,
} ) => {
	switch ( field.kind ) {
		case FieldKinds.CHIPS: {
			// The rules mark the refused chips only while the row is refused;
			// an unticked row only those past the server's limits.
			const refused = invalid
				? invalidSources(
						field.key,
						entry?.value,
						Boolean( entry?.send )
				  )
				: [];
			return (
				<TagInput
					variant="silver"
					size="lg"
					value={ entry?.value ?? [] }
					onChange={ onChange }
					placeholder={ __( 'Type a source and press Enter' ) }
					ariaLabel={ field.header }
					ariaInvalid={ invalid }
					ariaDescribedBy={ errorId }
					isTagInvalid={ ( tag, index ) =>
						Boolean( refused[ index ] )
					}
					disabled={ disabled }
					separators
					collapse
					below={ bubble }
				/>
			);
		}
		case FieldKinds.CHOICES:
			return (
				<div
					role="group"
					aria-label={ field.groupLabel ?? field.header }
					aria-describedby={ errorId }
					className={ styles.choices }
				>
					{ field.options.map( ( option ) => {
						const checked = ( entry?.value ?? [] ).includes(
							option.value
						);
						const id = `tm-header-${ field.key }-${ option.value }`;
						return (
							<label
								key={ option.value }
								htmlFor={ id }
								className={ styles.chip }
							>
								<Checkbox
									filled
									id={ id }
									checked={ checked }
									invalid={ invalid }
									disabled={ disabled }
									onChange={ () =>
										onToggleChoice( option.value )
									}
								/>
								{ option.label }
							</label>
						);
					} ) }
				</div>
			);
		case FieldKinds.SWITCH:
			return (
				<span className={ styles.switch }>
					<Toggle
						active={ Boolean( entry?.value ) }
						disabled={ disabled }
						onClick={ () => onChange( ! entry?.value ) }
						label={ field.header }
					/>
				</span>
			);
		case FieldKinds.FIXED:
			return (
				<span className={ styles.fixed }>
					{ entry?.value ?? field.options[ 0 ].value }
				</span>
			);
		case FieldKinds.SELECT:
			return (
				<Select
					options={ choiceOptions( field.options, field.labelOnly ) }
					value={ entry?.value }
					// A meaning-only row shows the option's label as it is.
					valueLabel={
						field.labelOnly || field.triggerMeaningOnly
							? undefined
							: chosenChoice( field.options, entry?.value )
					}
					onChange={ onChange }
					placeholder={ field.placeholder ?? SELECT_PLACEHOLDER }
					ariaLabel={ field.header }
					ariaDescribedBy={ errorId }
					size="lg"
					menuWidth="max-content"
					error={ invalid }
					disabled={ disabled }
					align="right"
				/>
			);
		case FieldKinds.FLAG:
			// The tick alone adds the directive: no control here.
			return null;
		case FieldKinds.SECONDS:
			return (
				<span className={ styles.seconds }>
					<span className={ styles.secondsInput }>
						<TextInput
							size="xl"
							value={ entry?.value ?? '' }
							onChange={ onChange }
							ariaLabel={ sprintf(
								/* translators: %s: the header's name, e.g. "Access-Control-Max-Age" */
								__( '%s in seconds' ),
								field.header
							) }
							invalid={ invalid }
							ariaDescribedBy={ errorId }
							disabled={ disabled }
						/>
					</span>
					{ hint && <span className={ styles.hint }>{ hint }</span> }
				</span>
			);
		default:
			return (
				<TextInput
					size="xl"
					value={ entry?.value ?? '' }
					onChange={ onChange }
					placeholder={ field.placeholder }
					ariaLabel={ field.header }
					invalid={ invalid }
					ariaDescribedBy={ errorId }
					disabled={ disabled }
				/>
			);
	}
};

// How wide a row's control is (Settings design): a field, a select or a fixed
// value 300px (a fixed value starts at the column's left edge), the CORS
// methods and the sandbox exceptions 499px, a bare switch its own width.
const VALUE_WIDTH = {
	[ FieldKinds.CHOICES ]: styles.valueWide,
	[ FieldKinds.SWITCH ]: styles.valueSwitch,
};

const FieldRow = ( {
	policy,
	field,
	entry,
	hint,
	error,
	disabled,
	onToggleSend,
	onChange,
	onToggleChoice,
} ) => {
	// Two policies may name a row alike (HSTS and CORS `max_age`).
	const errorId = error
		? `tm-header-${ policy }-${ field.key }-error`
		: undefined;
	const chips = FieldKinds.CHIPS === field.kind;
	// A flag's tick is its only control, so its error is the tick's, said in
	// the note under its description ahead of the caution, never in a bubble
	// floating over the next row (the last row's would cover the save bar).
	const flag = FieldKinds.FLAG === field.kind;
	const caution = cautioned( field, entry );
	const flagError = flag && error ? errorText( field, error ) : null;
	const note =
		flagError && caution
			? joinSentences( flagError, field.caution )
			: flagError || ( caution && field.caution );
	// Under the value, floating over the next row: the card's edge is beside it.
	// A bare switch has the bubble end where it ends, as wide as a field. A chip
	// field carries it under itself, so it moves with the field when the field
	// expands.
	const bubble = error && ! flag && (
		<FieldBubble
			id={ errorId }
			className={
				styles.valueSwitch === VALUE_WIDTH[ field.kind ]
					? styles.bubbleEnd
					: undefined
			}
			stack
		>
			{ errorText( field, error ) }
		</FieldBubble>
	);
	const tickDescribedBy = note ? cautionId( field ) : undefined;

	return (
		<div
			className={ classNames(
				styles.row,
				! disabled && styles.rowClickable
			) }
			onClick={ rowClickHandler( disabled ? undefined : onToggleSend ) }
			onMouseDown={ disabled ? undefined : keepWordsUnselected }
			role="presentation"
		>
			<div className={ styles.item }>
				<Checkbox
					filled
					className={ styles.send }
					checked={ Boolean( entry?.send ) }
					error={ flag && Boolean( error ) }
					disabled={ disabled }
					onChange={ onToggleSend }
					aria-describedby={ tickDescribedBy }
					aria-label={ sprintf(
						/* translators: %s: an HTTP header or a CSP directive, e.g. "default-src" */
						__( 'Send %s' ),
						field.header
					) }
				/>
				<div className={ styles.name }>
					<span className={ styles.label }>{ field.header }</span>
					<span className={ styles.rowDescription }>
						{ field.description }
					</span>
					{ note && (
						<Note
							id={ cautionId( field ) }
							tone="caution"
							fill
							className={ styles.caution }
						>
							{ note }
						</Note>
					) }
				</div>
			</div>
			{ /* A click anywhere in a chip field (a chip, the gap between
			     chips, "+N more") is the field's, never the row's tick. */ }
			<div
				className={ classNames(
					styles.value,
					VALUE_WIDTH[ field.kind ]
				) }
				data-row-control={ chips ? '' : undefined }
			>
				<FieldControl
					field={ field }
					entry={ entry }
					hint={ hint }
					invalid={ Boolean( error ) }
					errorId={ errorId }
					bubble={ chips ? bubble : undefined }
					disabled={ disabled }
					onChange={ onChange }
					onToggleChoice={ onToggleChoice }
				/>
				{ ! chips && bubble }
			</div>
		</div>
	);
};

/**
 * One security header policy on Settings → Security headers (Settings design):
 * its name and description beside the switch that turns the policy on, one
 * row per header or directive — ticked to be sent, with its value — and a
 * footer with an optional note and Reset to defaults. An edit is saved from
 * the page's "Unsaved changes" bar, which the form registers with. Pure
 * render: the form is `useHeaderPolicy`, which the card calls for its own
 * policy.
 *
 * @param {Object} props
 * @param {string} props.policy       one of `HeaderPolicies`
 * @param {string} props.title        also the switch's accessible name
 * @param {string} props.description
 * @param {Array}  props.groups       `{ key, title?, fields }` — rows, optionally grouped
 * @param {Node}   [props.lead]       a row above the groups that is not one of
 *                                    the policy's (CSP's learning mode)
 * @param {string} [props.footerNote] what the footer says beside Reset to defaults
 * @param {Object} [props.landing]    `{ id, ref, landed }` — the card is a section
 *                                    other places land on (`sections.js`)
 */
export const HeaderPolicyCard = ( {
	policy,
	title,
	description,
	groups,
	lead,
	footerNote,
	landing,
} ) => {
	const form = useHeaderPolicy( policy );
	const disabled = ! form.ready;
	const titleId = `tm-header-policy-${ useId() }`;

	return (
		<section
			id={ landing?.id }
			ref={ landing?.ref }
			tabIndex={ landing ? -1 : undefined }
			className={ classNames(
				styles.section,
				landing && styles.landingTarget,
				landing?.landed && styles.landed
			) }
			aria-labelledby={ titleId }
		>
			<div className={ styles.head }>
				<div className={ styles.heading }>
					<h2 id={ titleId } className={ styles.title }>
						{ title }
					</h2>
					<p className={ styles.description }>{ description }</p>
				</div>
				<span className={ styles.enabled }>
					<Toggle
						active={ Boolean( form.draft?.enabled ) }
						unknown={ disabled }
						disabled={ disabled }
						onClick={ form.onToggleEnabled }
						label={ title }
					/>
				</span>
			</div>
			<div ref={ form.rowsRef } className={ styles.groups }>
				{ lead }
				{ groups.map( ( group ) => (
					<div key={ group.key }>
						{ group.title && (
							<h3 className={ styles.groupTitle }>
								{ group.title }
							</h3>
						) }
						<div className={ styles.rows }>
							{ group.fields.map( ( field ) => (
								<FieldRow
									key={ field.key }
									policy={ policy }
									field={ field }
									entry={ form.draft?.fields?.[ field.key ] }
									hint={ form.hint( field.key ) }
									error={ form.errors[ field.key ] }
									disabled={ disabled }
									onToggleSend={ () =>
										form.onToggleSend( field.key )
									}
									onChange={ ( value ) =>
										form.onChange( field.key, value )
									}
									onToggleChoice={ ( value ) =>
										form.onToggleChoice( field.key, value )
									}
								/>
							) ) }
						</div>
					</div>
				) ) }
			</div>
			<div className={ styles.footer }>
				{ footerNote && (
					<p className={ styles.footerNote }>{ footerNote }</p>
				) }
				<Button
					variant="secondary"
					size="lg"
					icon={ <RotateCcwIcon size={ 20 } strokeWidth={ 1.5 } /> }
					disabled={ ! form.canReset }
					onClick={ form.onReset }
				>
					{ __( 'Reset to defaults' ) }
				</Button>
			</div>
		</section>
	);
};
