import CacheRulesList from '../list';
import EditCacheRule from '../edit';
import { useRules } from './hooks/useRules';

const CacheRules = () => {
	const {
		view,
		editingRuleId,
		selectedTemplate,
		setSelectedTemplate,
		navigateToList,
		navigateToCreate,
		navigateToEdit,
	} = useRules();

	return (
		<>
			<CacheRulesList
				onNavigateToEdit={ navigateToEdit }
				onNavigateToCreate={ navigateToCreate }
			/>

			{ /* Create/edit is a slide-over drawer above the list. Mounted on
			     open so the form state starts fresh every time. */ }
			{ view !== 'list' && (
				<EditCacheRule
					ruleId={ view === 'edit' ? editingRuleId : null }
					selectedTemplate={ selectedTemplate }
					onSelectTemplate={ setSelectedTemplate }
					onNavigateToList={ navigateToList }
				/>
			) }
		</>
	);
};

export default CacheRules;
