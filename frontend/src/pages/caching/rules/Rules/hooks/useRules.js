import { useState } from '@wordpress/element';

/**
 * Owns the Rules tab navigation: which view is shown (list / create / edit),
 * the rule being edited, and the template chosen when creating.
 */
export const useRules = () => {
	const [ view, setView ] = useState( 'list' );
	const [ editingRuleId, setEditingRuleId ] = useState( null );
	const [ selectedTemplate, setSelectedTemplate ] = useState( null );

	const navigateToList = () => {
		setView( 'list' );
		setEditingRuleId( null );
		setSelectedTemplate( null );
	};

	const navigateToCreate = () => {
		setEditingRuleId( null );
		setSelectedTemplate( null );
		setView( 'create' );
	};

	const navigateToEdit = ( ruleId ) => {
		setEditingRuleId( ruleId );
		setView( 'edit' );
	};

	return {
		view,
		editingRuleId,
		selectedTemplate,
		setSelectedTemplate,
		navigateToList,
		navigateToCreate,
		navigateToEdit,
	};
};
