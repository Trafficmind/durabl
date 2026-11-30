import { __, sprintf } from 'lib/i18n';
import { ArrowRightIcon, EyeLucideIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { Checkbox } from 'components/Checkbox';
import { FieldBubble } from 'components/FieldBubble';
import { Note } from 'components/Note';
import { PageCard } from 'components/PageCard';
import { TextInput } from 'components/TextInput';
import MultiSelect from 'components/MultiSelect';
import { CHOICE_FIELD_PROPS } from '../AllChoiceValue';
import { BATCH_MAX, BATCH_MIN } from '../../databaseView';
import { boardStroke } from '../../../lib/iconStroke';
import { OperationConfirm } from '../OperationConfirm';
import { ReplacePreview } from './ReplacePreview';
import { useFindReplace } from './hooks/useFindReplace';
import s from './styles.module.css';

// The arrow between Find and Replace with, and the Preview button's icon
// (the shared Button draws its icon at 18px).
const ARROW = 20;

// The messages each field points at.
const FIND_ERROR_ID = 'tm-replace-find-error';
const TABLES_ERROR_ID = 'tm-replace-tables-error';
const COLUMNS_ERROR_ID = 'tm-replace-columns-error';
const BATCH_ERROR_ID = 'tm-replace-batch-error';
const BUTTON_ICON = 18;

// The scope row's selects: as tall as the text field beside them (TextInput
// `lg`, 40px), 12px in from the edge and 16px text, like the board's fields.
const SCOPE_SELECT_PROPS = {
	...CHOICE_FIELD_PROPS,
	styles: {
		...CHOICE_FIELD_PROPS.styles,
		control: { height: 40, paddingLeft: 12, paddingBlock: 0 },
		valueContainer: {
			...CHOICE_FIELD_PROPS.styles.valueContainer,
			fontSize: 16,
			lineHeight: '20px',
		},
		option: { fontSize: 16 },
	},
};

const CheckRow = ( { checked, onChange, label, help } ) => (
	// eslint-disable-next-line jsx-a11y/label-has-associated-control -- the Checkbox renders the input inside the label
	<label className={ s.check }>
		<Checkbox
			solid
			checked={ checked }
			onChange={ onChange }
			className={ s.box }
		/>
		<span className={ s.checkText }>
			<span>{ label }</span>
			{ help && <span className={ s.checkHelp }>{ help }</span> }
		</span>
	</label>
);

/**
 * Tools → Database's Find and replace card (Figma 10479:122381) and, once a
 * dry run matching the form exists, its Preview card (10479:122679) — two
 * cards, so the tab lists both without knowing about the preview.
 */
export const FindReplace = () => {
	const {
		formRef,
		form,
		setFind,
		setReplace,
		toggleMatchCase,
		toggleWholeWords,
		toggleRegex,
		toggleSerialized,
		setBatch,
		onFindBlur,
		onTablesBlur,
		onColumnsBlur,
		onBatchBlur,
		toggleBackup,
		errors,
		tableOptions,
		tablesValue,
		onTablesChange,
		isTableChosen,
		tablesLoading,
		columnOptions,
		columnsValue,
		onColumnsChange,
		columnsLoading,
		previewing,
		canPreview,
		handlePreview,
		result,
		showingAll,
		canShowAll,
		showAllLabel,
		matchesLoading,
		handleShowAll,
		pagination,
		exporting,
		handleExport,
		canReplace,
		replacing,
		askReplace,
		confirm,
	} = useFindReplace();

	return (
		<>
			<PageCard
				title={ __( 'Find and replace' ) }
				subtitle={
					<span className={ s.subtitle }>
						{ __(
							'Replace text across database tables, such as an old domain or file path'
						) }
					</span>
				}
				contentClassName={ s.form }
			>
				<form
					ref={ formRef }
					className={ s.formBody }
					noValidate
					onSubmit={ handlePreview }
				>
					<Note tone="caution" fill>
						<span>
							<strong className={ s.noteLead }>
								{ __(
									'Replacements change the database directly.'
								) }
							</strong>{ ' ' }
							{ __(
								'Preview the results and create a backup before applying changes.'
							) }
						</span>
					</Note>

					<div className={ s.pair }>
						<div className={ s.field }>
							<label
								className={ s.label }
								htmlFor="tm-replace-find"
							>
								{ __( 'Find' ) }
							</label>
							<TextInput
								id="tm-replace-find"
								size="lg"
								value={ form.find }
								invalid={ Boolean( errors.find ) }
								ariaDescribedBy={
									errors.find ? FIND_ERROR_ID : undefined
								}
								onChange={ setFind }
								onBlur={ onFindBlur }
							/>
							{ errors.find && (
								<FieldBubble id={ FIND_ERROR_ID } stack>
									{ errors.find }
								</FieldBubble>
							) }
						</div>
						<ArrowRightIcon
							width={ ARROW }
							height={ ARROW }
							strokeWidth={ boardStroke( ARROW ) }
							className={ s.arrow }
							aria-hidden="true"
						/>
						<div className={ s.field }>
							<label
								className={ s.label }
								htmlFor="tm-replace-with"
							>
								{ __( 'Replace with' ) }
							</label>
							<TextInput
								id="tm-replace-with"
								size="lg"
								value={ form.replace }
								onChange={ setReplace }
							/>
						</div>
					</div>

					<div className={ s.options }>
						<CheckRow
							checked={ form.match_case }
							onChange={ toggleMatchCase }
							label={ __( 'Match case' ) }
						/>
						<CheckRow
							checked={ form.whole_words }
							onChange={ toggleWholeWords }
							label={ __( 'Whole words only' ) }
						/>
						<CheckRow
							checked={ form.regex }
							onChange={ toggleRegex }
							label={ __( 'Use regular expression' ) }
							help={ __(
								'Use PCRE syntax and reference captured groups with $1, $2, and so on'
							) }
						/>
						<CheckRow
							checked={ form.serialized }
							onChange={ toggleSerialized }
							label={ __( 'Handle serialized data' ) }
							help={ __(
								'Preserves PHP serialized values when replacement lengths change'
							) }
						/>
					</div>

					<div className={ s.scope }>
						<div className={ s.field }>
							<span className={ s.label } id="tm-replace-tables">
								{ __( 'Tables' ) }
							</span>
							<MultiSelect
								{ ...SCOPE_SELECT_PROPS }
								options={ tableOptions }
								value={ tablesValue }
								onChange={ onTablesChange }
								isOptionSelected={ isTableChosen }
								isLoading={ tablesLoading }
								isClearable={ false }
								aria-labelledby="tm-replace-tables"
								invalid={ Boolean( errors.tables ) }
								ariaErrorMessage={ TABLES_ERROR_ID }
								onBlur={ onTablesBlur }
							/>
							{ errors.tables && (
								<FieldBubble id={ TABLES_ERROR_ID } stack>
									{ errors.tables }
								</FieldBubble>
							) }
						</div>
						<div className={ s.field }>
							<span className={ s.label } id="tm-replace-columns">
								{ __( 'Columns' ) }
							</span>
							<MultiSelect
								{ ...SCOPE_SELECT_PROPS }
								options={ columnOptions }
								value={ columnsValue }
								onChange={ onColumnsChange }
								isLoading={ columnsLoading }
								isClearable={ false }
								aria-labelledby="tm-replace-columns"
								invalid={ Boolean( errors.columns ) }
								ariaErrorMessage={ COLUMNS_ERROR_ID }
								onBlur={ onColumnsBlur }
							/>
							{ errors.columns && (
								<FieldBubble id={ COLUMNS_ERROR_ID } stack>
									{ errors.columns }
								</FieldBubble>
							) }
						</div>
						<div className={ s.field }>
							<label
								className={ s.label }
								htmlFor="tm-replace-batch"
							>
								{ __( 'Rows per batch' ) }
							</label>
							<TextInput
								id="tm-replace-batch"
								size="lg"
								value={ form.batch }
								invalid={ errors.batch }
								ariaDescribedBy={
									errors.batch ? BATCH_ERROR_ID : undefined
								}
								onChange={ setBatch }
								onBlur={ onBatchBlur }
							/>
							{ errors.batch && (
								<FieldBubble id={ BATCH_ERROR_ID } stack>
									{ sprintf(
										/* translators: 1: smallest, 2: largest batch. */
										__(
											'Enter a whole number from %1$d to %2$d'
										),
										BATCH_MIN,
										BATCH_MAX
									) }
								</FieldBubble>
							) }
						</div>
					</div>

					<div className={ s.footer }>
						<CheckRow
							checked={ form.backup }
							onChange={ toggleBackup }
							label={ __(
								'Back up affected tables before applying replacements'
							) }
						/>
						<Button
							variant="subtle"
							icon={
								<EyeLucideIcon
									size={ BUTTON_ICON }
									strokeWidth={ boardStroke( BUTTON_ICON ) }
								/>
							}
							loading={ previewing }
							type="submit"
							disabled={ ! canPreview }
						>
							{ __( 'Preview changes' ) }
						</Button>
					</div>
				</form>
			</PageCard>

			{ result && (
				<ReplacePreview
					result={ result }
					showingAll={ showingAll }
					canShowAll={ canShowAll }
					showAllLabel={ showAllLabel }
					matchesLoading={ matchesLoading }
					onShowAll={ handleShowAll }
					pagination={ pagination }
					exporting={ exporting }
					onExport={ handleExport }
					canReplace={ canReplace }
					replacing={ replacing }
					onReplace={ askReplace }
				/>
			) }

			<OperationConfirm confirm={ confirm } />
		</>
	);
};
