import classNames from 'classnames';
import { PageContainer } from 'components/PageContainer';
import OWASPConfiguration from './components/OWASPConfiguration/OWASPConfiguration';
import OWASPRuleGroups from './components/OWASPRuleGroups/OWASPRuleGroups';
import OWASPRulesTable from './components/OWASPRulesTable';
import { useWafRules } from './hooks/useWafRules';
import { OWASP_RULES_ANCHOR } from 'lib/owaspRulesLink';
import styles from './waf-rules.module.css';

const WafRules = () => {
	const {
		rulesRef,
		rulesLanded,
		unavailable,
		rules,
		isLoading,
		groups,
		currentGroupId,
		setCurrentGroupId,
		search,
		setSearch,
		statusFilter,
		setStatusFilter,
		savingIds,
		handleToggle,
		handleRowToggle,
		rangeStart,
		rangeEnd,
		totalItems,
		showPagination,
		perPage,
		setPerPage,
		canGoPrev,
		canGoNext,
		onPrev,
		onNext,
	} = useWafRules();

	return (
		<>
			<OWASPConfiguration />
			<div
				ref={ rulesRef }
				id={ OWASP_RULES_ANCHOR }
				className={ classNames(
					styles.rulesSection,
					rulesLanded && styles.rulesLanded
				) }
			>
				<PageContainer wrap="wrap">
					<div className={ styles.groupsCol }>
						<OWASPRuleGroups
							groups={ groups }
							currentGroupId={ currentGroupId }
							onGroupChange={ setCurrentGroupId }
						/>
					</div>
					<OWASPRulesTable
						rules={ rules }
						isLoading={ isLoading }
						unavailable={ unavailable }
						search={ search }
						setSearch={ setSearch }
						statusFilter={ statusFilter }
						setStatusFilter={ setStatusFilter }
						savingIds={ savingIds }
						handleToggle={ handleToggle }
						handleRowToggle={ handleRowToggle }
						rangeStart={ rangeStart }
						rangeEnd={ rangeEnd }
						totalItems={ totalItems }
						showPagination={ showPagination }
						perPage={ perPage }
						setPerPage={ setPerPage }
						canGoPrev={ canGoPrev }
						canGoNext={ canGoNext }
						onPrev={ onPrev }
						onNext={ onNext }
					/>
				</PageContainer>
			</div>
		</>
	);
};

export default WafRules;
