import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { TextArea } from 'components/TextArea';
import { FieldBubble } from 'components/FieldBubble';
import styles from '../ruleEditor.module.css';
import s from './styles.module.css';

// The mode switch. Both labels are translated up front and the current one
// picked by key (see frontend/CLAUDE.md → i18n).
const TOGGLE_LABEL = {
	edit: __( 'Edit expression' ),
	back: __( 'Back to rules view' ),
};

// What an empty preview says; the raw editor starts blank.
const EMPTY_PREVIEW = __( 'Add conditions to build your rule expression' );

const EDITOR_ROWS = 4;

// One drawer is open at a time, so one id names its expression's error.
const ERROR_ID = 'rule-expression-error';

/**
 * The Expression block of the Custom Rule and Rate Limit Rule drawers (Figma
 * 10595:222128): a title with "Edit expression" at its right over the
 * expression the condition builder compiles, shown read-only with numbered
 * lines, or — through that link — the same text as a raw editor for what the
 * builder cannot model ("Back to rules view" returns to the builder).
 *
 * @param {Object}   props
 * @param {string}   props.expression   the compiled or hand-written expression
 * @param {boolean}  props.editMode     the raw editor is open
 * @param {Function} props.onToggleEdit switches between preview and raw editor
 * @param {Function} props.onChange     `(value) => void`, raw editor only
 * @param {boolean}  [props.readOnly]   a rule managed on the platform: no
 *                                      switch, and an open editor is disabled
 * @param {boolean}  [props.invalid]    the critical border on the preview or the
 *                                      editor (a refused or missing expression)
 * @param {string}   [props.error]      the message under it, which the box
 *                                      points at
 */
export const ExpressionField = ( {
	expression,
	editMode,
	onToggleEdit,
	onChange,
	readOnly = false,
	invalid = false,
	error = null,
} ) => (
	<div className={ styles.field }>
		<div className={ s.head }>
			<span className={ styles.fieldLabel }>{ __( 'Expression' ) }</span>
			{ ! readOnly && (
				<Button
					variant="link"
					size="sm"
					className={ s.toggle }
					onClick={ onToggleEdit }
				>
					{ TOGGLE_LABEL[ editMode ? 'back' : 'edit' ] }
				</Button>
			) }
		</div>
		{ editMode ? (
			<div className={ s.editor }>
				<TextArea
					mono
					size="lg"
					ariaLabel={ __( 'Expression' ) }
					value={ expression }
					rows={ EDITOR_ROWS }
					disabled={ readOnly }
					spellCheck={ false }
					onChange={ onChange }
					invalid={ invalid }
					ariaDescribedBy={ error ? ERROR_ID : undefined }
				/>
			</div>
		) : (
			<div
				className={ classNames( s.preview, invalid && s.invalid ) }
				role="group"
				aria-label={ __( 'Expression' ) }
				aria-describedby={ error ? ERROR_ID : undefined }
				// Invalid, the preview takes the focus a refused submit moves
				// (`lib/focusFirstInvalid`) — never a Tab stop — and is read with
				// its message.
				data-invalid={ invalid ? 'true' : undefined }
				tabIndex={ invalid ? -1 : undefined }
			>
				{ expression ? (
					expression.split( '\n' ).map( ( line, i ) => (
						<div className={ s.line } key={ i }>
							<span className={ s.number } aria-hidden="true">
								{ i + 1 }
							</span>
							<span className={ s.text }>{ line }</span>
						</div>
					) )
				) : (
					<span className={ s.placeholder }>{ EMPTY_PREVIEW }</span>
				) }
			</div>
		) }
		{ /* Under the box: the drawer clips what sticks out beside it. */ }
		{ error && (
			<FieldBubble id={ ERROR_ID } stack>
				{ error }
			</FieldBubble>
		) }
	</div>
);
