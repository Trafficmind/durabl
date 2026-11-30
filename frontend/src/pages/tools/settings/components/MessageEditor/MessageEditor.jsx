import classNames from 'classnames';
import { __ } from 'lib/i18n';
import {
	AlignCenterIcon,
	AlignLeftIcon,
	ImageIcon,
	LinkLucideIcon,
	ListIcon,
	ListOrderedIcon,
	QuoteIcon,
} from 'assets/icons';
import { Select } from 'components/Select';
import { boardStroke } from '../../../lib/iconStroke';
import { BLOCK_TAGS } from '../../../lib/lockoutMessage';
import { useMessageEditor } from './hooks/useMessageEditor';
import styles from './styles.module.css';

// The text style each block tag the editor writes is offered as.
const BLOCK_LABEL = {
	p: __( 'Paragraph' ),
	h2: __( 'Heading' ),
	h3: __( 'Subheading' ),
};

// One list: the menu offers exactly the tags `blockTagOf()` reports.
const BLOCK_OPTIONS = BLOCK_TAGS.map( ( tag ) => ( {
	value: tag,
	label: BLOCK_LABEL[ tag ],
} ) );

const MODES = [
	{ key: 'visual', label: __( 'Visual' ) },
	{ key: 'html', label: __( 'HTML' ) },
];

// The toolbar's icons at 20px with the board's 1.3px line (Figma 10421:175331).
const ICON = { size: 20, strokeWidth: boardStroke( 20 ) };

/**
 * A light rich-text editor for the visitors' message: a block menu, bold and
 * italic, lists, a quote, alignment, a link and an image, and an HTML view of
 * the same value. Writes HTML through `onChange`.
 *
 * @param {Object}   props
 * @param {string}   props.id       id of the editing surface (for its label)
 * @param {string}   props.labelId  id of the visible label, which names the
 *                                  visual surface (a `div` cannot be the target
 *                                  of a `<label htmlFor>`)
 * @param {string}   props.value    the message HTML
 * @param {Function} props.onChange `( html ) => void`
 * @param {boolean}  props.disabled no editing
 */
export const MessageEditor = ( { id, labelId, value, onChange, disabled } ) => {
	const editor = useMessageEditor( { value, onChange, disabled } );
	const visual = 'visual' === editor.mode;
	const formatting = ! visual || disabled;

	const tools = [
		[
			{
				key: 'bold',
				label: __( 'Bold' ),
				onClick: editor.bold,
				text: 'B',
			},
			{
				key: 'italic',
				label: __( 'Italic' ),
				onClick: editor.italic,
				text: 'I',
				textClass: styles.italic,
			},
		],
		[
			{
				key: 'bullets',
				label: __( 'Bulleted list' ),
				onClick: editor.bulletList,
				icon: <ListIcon { ...ICON } />,
			},
			{
				key: 'numbers',
				label: __( 'Numbered list' ),
				onClick: editor.numberedList,
				icon: <ListOrderedIcon { ...ICON } />,
			},
			{
				key: 'quote',
				label: __( 'Quote' ),
				onClick: editor.quote,
				icon: <QuoteIcon { ...ICON } />,
			},
			{
				key: 'left',
				label: __( 'Align left' ),
				onClick: editor.alignLeft,
				icon: <AlignLeftIcon { ...ICON } />,
			},
			{
				key: 'center',
				label: __( 'Align center' ),
				onClick: editor.alignCenter,
				icon: <AlignCenterIcon { ...ICON } />,
			},
			{
				key: 'link',
				label: __( 'Insert link' ),
				onClick: editor.link,
				icon: <LinkLucideIcon { ...ICON } />,
			},
			{
				key: 'image',
				label: __( 'Insert image' ),
				onClick: editor.image,
				icon: <ImageIcon { ...ICON } />,
			},
		],
	];

	return (
		<div className={ styles.editor }>
			<div className={ styles.bar }>
				<div
					className={ styles.toolbar }
					role="toolbar"
					aria-label={ __( 'Formatting' ) }
				>
					<Select
						className={ styles.blockSelect }
						options={ BLOCK_OPTIONS }
						value={ editor.blockTag }
						onChange={ editor.setBlock }
						ariaLabel={ __( 'Text style' ) }
						disabled={ formatting }
						compact
					/>
					{ tools.map( ( group ) => (
						<div key={ group[ 0 ].key } className={ styles.group }>
							{ group.map( ( tool ) => (
								<button
									key={ tool.key }
									type="button"
									className={ styles.tool }
									aria-label={ tool.label }
									title={ tool.label }
									disabled={ formatting }
									onMouseDown={ editor.keepSelection }
									onClick={ tool.onClick }
								>
									{ tool.icon ?? (
										<span
											className={ tool.textClass }
											aria-hidden="true"
										>
											{ tool.text }
										</span>
									) }
								</button>
							) ) }
						</div>
					) ) }
				</div>
				<div
					className={ styles.modes }
					role="group"
					aria-label={ __( 'Editor mode' ) }
				>
					{ MODES.map( ( mode ) => (
						<button
							key={ mode.key }
							type="button"
							className={ classNames(
								styles.mode,
								mode.key === editor.mode && styles.modeActive
							) }
							aria-pressed={ mode.key === editor.mode }
							onClick={ () => editor.setMode( mode.key ) }
						>
							{ mode.label }
						</button>
					) ) }
				</div>
			</div>
			{ visual ? (
				<div
					id={ id }
					ref={ editor.editorRef }
					className={ styles.surface }
					contentEditable={ ! disabled }
					suppressContentEditableWarning
					role="textbox"
					aria-labelledby={ labelId }
					aria-multiline="true"
					tabIndex={ 0 }
					onInput={ editor.handleInput }
					onPaste={ editor.handlePaste }
				/>
			) : (
				<textarea
					id={ id }
					className={ styles.html }
					value={ value }
					disabled={ disabled }
					spellCheck={ false }
					onChange={ editor.handleHtmlChange }
				/>
			) }
		</div>
	);
};
