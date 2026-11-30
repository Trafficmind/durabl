import { __ } from 'lib/i18n';
import { Select } from 'components/Select';
import { Button } from 'components/Button';
import ErrorBanner from 'components/ErrorBanner';
import {
	CACHE_RULE_TEMPLATES,
	MATCH_TYPE_OPTIONS,
	MATCH_TYPES,
} from '../constants';
import { Drawer } from 'components/Drawer';
import { Field } from '../components/fields';
import { TextInput } from 'components/TextInput';
import { FieldBubble } from 'components/FieldBubble';
import { ExpressionEditor } from '../components/matchForm/ExpressionEditor';
import RuleActionForm from '../components/actionForm/RuleActionForm';
import { useEditCacheRule } from './hooks/useEditCacheRule';
import s from './styles.module.css';

// Looked up, never chosen by a ternary between two `__()` calls.
const DRAWER_TITLE = {
	create: __( 'Create custom rule' ),
	edit: __( 'Edit caching rule' ),
};

const SUBMIT_LABEL = {
	saving: __( 'Saving…' ),
	create: __( 'Create rule' ),
	edit: __( 'Save' ),
};

// Name the Template and Match selects, which take no `id` for a `htmlFor` to reach.
const TEMPLATE_LABEL_ID = 'rule-template-label';
const MATCH_LABEL_ID = 'rule-match-label';
const NAME_ERROR_ID = 'rule-name-error';

const TEMPLATE_OPTIONS = CACHE_RULE_TEMPLATES.filter(
	( t ) => t.showOnEditPage
).map( ( t ) => ( { value: t.type, label: t.title } ) );

const EditCacheRule = ( {
	ruleId,
	selectedTemplate,
	onSelectTemplate,
	onNavigateToList,
} ) => {
	const {
		formRef,
		isCreating,
		ready,
		error,
		loadError,
		onRetry,
		isSubmitting,
		name,
		setName,
		nameError,
		expression,
		setExpression,
		matchType,
		setMatchType,
		cacheAction,
		setCacheAction,
		edgeTTL,
		setEdgeTTL,
		browserTTL,
		setBrowserTTL,
		cacheKey,
		setCacheKey,
		originPass,
		setOriginPass,
		originCache,
		setOriginCache,
		onSubmit,
	} = useEditCacheRule( { ruleId, selectedTemplate, onNavigateToList } );

	return (
		<Drawer
			open
			onClose={ onNavigateToList }
			title={ DRAWER_TITLE[ isCreating ? 'create' : 'edit' ] }
			spacious
			className={ s.drawer }
		>
			{ /* The drawer's panel already gaps its children, hence `flush`.
			     `error` is the sentence shown; the raw error travels beside it
			     purely so the banner can read an entitlement refusal off it and
			     drop the red block for a warning. */ }
			{ error && (
				<ErrorBanner
					message={ error }
					error={ loadError }
					onRetry={ onRetry }
					flush
				/>
			) }

			{ ! ready && ! error && (
				<p className={ s.status }>{ __( 'Loading…' ) }</p>
			) }

			{ /* The form is gated on the rule having been read, not on the
			     query having stopped loading: a failed read settles as "not
			     loading" with no data, and the create defaults underneath it
			     are a shape to paint, never a payload — see the hook. */ }
			{ ready && (
				<form
					ref={ formRef }
					noValidate
					className={ s.form }
					onSubmit={ ( e ) => {
						e.preventDefault();
						onSubmit();
					} }
				>
					<Field label={ __( 'Name' ) } htmlFor="rule-name">
						<TextInput
							id="rule-name"
							size="xl"
							value={ name }
							onChange={ setName }
							placeholder={ __( 'Rule name' ) }
							invalid={ !! nameError }
							ariaDescribedBy={
								nameError ? NAME_ERROR_ID : undefined
							}
						/>
						{ /* Under the field: the drawer clips what sticks out
						     beside it. */ }
						{ nameError && (
							<FieldBubble id={ NAME_ERROR_ID } stack>
								{ nameError }
							</FieldBubble>
						) }
					</Field>

					{ isCreating && (
						<Field
							label={ __( 'Template' ) }
							labelId={ TEMPLATE_LABEL_ID }
						>
							<Select
								size="lg"
								options={ TEMPLATE_OPTIONS }
								value={ selectedTemplate }
								onChange={ onSelectTemplate }
								placeholder={ __( 'Create new caching rule' ) }
								ariaLabelledBy={ TEMPLATE_LABEL_ID }
							/>
						</Field>
					) }

					<Field
						label={ __( 'When a request matches' ) }
						labelId={ MATCH_LABEL_ID }
						variant="section"
					>
						<Select
							size="lg"
							options={ MATCH_TYPE_OPTIONS }
							value={ matchType }
							onChange={ setMatchType }
							ariaLabelledBy={ MATCH_LABEL_ID }
						/>
						{ matchType === MATCH_TYPES.CUSTOM && (
							<ExpressionEditor
								expression={ expression }
								setExpression={ setExpression }
							/>
						) }
					</Field>

					<RuleActionForm
						cacheAction={ cacheAction }
						setCacheAction={ setCacheAction }
						edgeTTL={ edgeTTL }
						setEdgeTTL={ setEdgeTTL }
						browserTTL={ browserTTL }
						setBrowserTTL={ setBrowserTTL }
						cacheKey={ cacheKey }
						setCacheKey={ setCacheKey }
						originPass={ originPass }
						setOriginPass={ setOriginPass }
						originCache={ originCache }
						setOriginCache={ setOriginCache }
					/>

					<div className={ s.footer }>
						<Button
							variant="secondary"
							size="lg"
							onClick={ onNavigateToList }
							disabled={ isSubmitting }
						>
							{ __( 'Cancel' ) }
						</Button>
						<Button
							type="submit"
							size="lg"
							disabled={ isSubmitting }
						>
							{
								SUBMIT_LABEL[
									( isSubmitting && 'saving' ) ||
										( isCreating ? 'create' : 'edit' )
								]
							}
						</Button>
					</div>
				</form>
			) }
		</Drawer>
	);
};

export default EditCacheRule;
