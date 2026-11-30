import { useState, useEffect } from '@wordpress/element';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import {
	useCacheRuleQuery,
	useCreateCacheRuleMutation,
	useEditCacheRuleMutation,
} from '../../hooks/useCacheRulesApi';
import {
	MATCH_TYPES,
	CACHE_ELIGIBILITY_TYPES,
	CACHE_RULE_TEMPLATES,
} from '../../constants';
import {
	DEFAULT_EDGE_TTL,
	DEFAULT_BROWSER_TTL,
	DEFAULT_CACHE_KEY,
	isRuleLoaded,
	ruleToDraft,
	buildRulePayload,
} from './cacheRuleDraft';
import { __ } from 'lib/i18n';
import {
	isTrafficmindUnavailable,
	trafficmindConnectionMessage,
} from 'lib/trafficmindConnection';

export const useEditCacheRule = ( {
	ruleId,
	selectedTemplate,
	onNavigateToList,
} ) => {
	// A refused Save focuses the first field it marked.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const isCreating = ! ruleId;

	// ── Queries & mutations ───────────────────────────────────────────────────
	const ruleQuery = useCacheRuleQuery( ruleId );
	const createMutation = useCreateCacheRuleMutation();
	const editMutation = useEditCacheRuleMutation();

	// The drawer never edits a rule it has not read — see `cacheRuleDraft.js`
	// for what one Save on the unread defaults would replace.
	const ready = isCreating || isRuleLoaded( ruleQuery.data );

	// ── Form state ────────────────────────────────────────────────────────────
	const [ name, setName ] = useState( '' );
	const [ expression, setExpression ] = useState( '' );
	const [ matchType, setMatchType ] = useState( MATCH_TYPES.CUSTOM );
	const [ cacheAction, setCacheAction ] = useState(
		CACHE_ELIGIBILITY_TYPES.ELIGIBLE
	);
	const [ edgeTTL, setEdgeTTL ] = useState( DEFAULT_EDGE_TTL );
	const [ browserTTL, setBrowserTTL ] = useState( DEFAULT_BROWSER_TTL );
	const [ cacheKey, setCacheKey ] = useState( DEFAULT_CACHE_KEY );
	const [ originPass, setOriginPass ] = useState( false );
	const [ originCache, setOriginCache ] = useState( false );
	const [ nameError, setNameError ] = useState( '' );

	// ── Template initialisation (create mode) ─────────────────────────────────
	useEffect( () => {
		if ( ! isCreating || ! selectedTemplate ) {
			return;
		}
		const tpl = CACHE_RULE_TEMPLATES.find(
			( t ) => t.type === selectedTemplate
		);
		if ( ! tpl ) {
			return;
		}
		setExpression( tpl.expression || '' );
		setMatchType( tpl.matchType || MATCH_TYPES.ALL );
		setCacheAction( tpl.cacheAction || CACHE_ELIGIBILITY_TYPES.ELIGIBLE );
		setEdgeTTL( tpl.edgeTTL || DEFAULT_EDGE_TTL );
		setBrowserTTL( tpl.browserTTL || DEFAULT_BROWSER_TTL );
	}, [ selectedTemplate, isCreating ] );

	// ── Rule data initialisation (edit mode) ──────────────────────────────────
	useEffect( () => {
		if ( ! isRuleLoaded( ruleQuery.data ) ) {
			return;
		}
		const draft = ruleToDraft( ruleQuery.data.data );
		setName( draft.name );
		setExpression( draft.expression );
		setMatchType( draft.matchType );
		setCacheAction( draft.cacheAction );
		setEdgeTTL( draft.edgeTTL );
		setBrowserTTL( draft.browserTTL );
		setCacheKey( draft.cacheKey );
		setOriginPass( draft.originPass );
		setOriginCache( draft.originCache );
	}, [ ruleQuery.data ] );

	// ── Submit ────────────────────────────────────────────────────────────────
	const onSubmit = () => {
		// Backstop behind the screen's own gate: no form is rendered until the
		// rule has landed, so nothing here can be submitted from defaults.
		if ( ! ready ) {
			return;
		}
		if ( ! name.trim() ) {
			setNameError( __( 'Enter a name for the caching rule' ) );
			focusInvalid();
			return;
		}
		setNameError( '' );

		const payload = buildRulePayload( {
			name,
			expression,
			matchType,
			cacheAction,
			edgeTTL,
			browserTTL,
			cacheKey,
			originPass,
			originCache,
		} );

		if ( isCreating ) {
			createMutation.mutate( payload, { onSuccess: onNavigateToList } );
		} else {
			editMutation.mutate(
				{ ...payload, ruleId },
				{ onSuccess: onNavigateToList }
			);
		}
	};

	const error = ruleQuery.isError
		? isTrafficmindUnavailable( ruleQuery.error )
			? trafficmindConnectionMessage()
			: __( 'Could not load the caching rule' )
		: null;

	return {
		formRef,
		isCreating,
		// True once the rule is on screen — in create mode from the start.
		// The form renders on this, never on `! isLoading`.
		ready,
		error,
		// Wrapped, so the click event never lands on `refetch()`'s options
		// argument.
		onRetry: () => ruleQuery.refetch(),
		loadError: ruleQuery.error,
		isSubmitting: createMutation.isPending || editMutation.isPending,
		name,
		// An edit of the name answers its error.
		setName: ( value ) => {
			setName( value );
			setNameError( '' );
		},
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
	};
};
