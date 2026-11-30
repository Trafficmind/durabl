import { DisabledFieldset } from 'components/DisabledFieldset';
import ScoringRulePanel from '../components/ScoringRulePanel';
import ModulesPanel from '../components/ModulesPanel';
import CategoriesPanel from '../components/CategoriesPanel';
import { useBotDetectionSettingsForm } from './hooks/useBotDetectionSettingsForm';
import { PageContainer } from 'components/PageContainer';

/**
 * AI Bot Detection → Settings (Figma): the Scoring Rule card (with the detection
 * mode in its header) and the Modules card, saved automatically as one payload
 * once an edit rests (`useBotDetectionSettingsForm`). The Categories table stands
 * under the modules; a module's Configuration link scrolls to it.
 */
export const BotDetectionSettings = () => {
	const {
		unavailable,
		keepControls,
		form,
		setForm,
		categoriesRef,
		openCategories,
		ready,
		placeholder,
	} = useBotDetectionSettingsForm();

	return (
		<PageContainer direction="column">
			<DisabledFieldset disabled={ ! ready }>
				<ScoringRulePanel
					form={ form }
					setForm={ setForm }
					ready={ ready }
					placeholder={ placeholder }
				/>
			</DisabledFieldset>

			<DisabledFieldset disabled={ ! ready }>
				<ModulesPanel
					form={ form }
					setForm={ setForm }
					placeholder={ placeholder }
					unavailable={ unavailable }
					keepControls={ keepControls }
					onNavigateCategories={ openCategories }
				/>
			</DisabledFieldset>

			{ /* Outside the fieldsets: it reads its own query and writes each
			     category's status on its own, so it neither depends on this
			     snapshot nor replaces it. */ }
			<div ref={ categoriesRef }>
				<CategoriesPanel />
			</div>
		</PageContainer>
	);
};
