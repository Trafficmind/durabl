import { __ } from 'lib/i18n';

import { ConfirmModal } from 'components/ConfirmModal';
import { NoData } from 'components/NoData';
import { TablePagination } from 'components/TablePagination';
import CacheRulesToolbar from './CacheRulesToolbar';
import { RuleCard } from './components/RuleCard';
import { useCacheRulesList, getRuleLabel } from './hooks/useCacheRulesList';
import { PageCard } from 'components/PageCard';

import s from './styles.module.css';

const CacheRulesList = ( { onNavigateToEdit, onNavigateToCreate } ) => {
	const {
		unavailable,
		keepControls,
		showToolbar,
		isLoading,
		emptyText,
		rules,
		pagination,
		search,
		handleSearch,
		actionFilter,
		handleActionFilter,
		handleToggle,
		deleteTarget,
		setDeleteTarget,
		handleDelete,
	} = useCacheRulesList();

	return (
		<PageCard contentClassName={ s.listCard }>
			{ /* This card builds its own toolbar rather than going through
			     `DataTable`, so the shared suppression does not reach it. */ }
			{ showToolbar && (
				<CacheRulesToolbar
					search={ search }
					onSearchChange={ handleSearch }
					actionFilter={ actionFilter }
					onActionFilterChange={ handleActionFilter }
					onCreateClick={ onNavigateToCreate }
					// The rule could only be refused: no domain is linked yet.
					createDisabled={ keepControls }
				/>
			) }

			{ ( isLoading || rules.length === 0 ) && (
				<NoData
					unavailable={ unavailable }
					height={ 250 }
					label={ isLoading ? __( 'Loading…' ) : emptyText }
				/>
			) }

			{ ! isLoading && rules.length > 0 && (
				<div className={ s.grid }>
					{ rules.map( ( rule ) => (
						<RuleCard
							key={ rule.id }
							name={ rule.name }
							summary={ getRuleLabel( rule.expression ) }
							enabled={ rule.enabled }
							onToggle={ () =>
								handleToggle( rule.id, rule.enabled )
							}
							onEdit={ () => onNavigateToEdit( rule.id ) }
							onDelete={ () => setDeleteTarget( rule ) }
						/>
					) ) }
				</div>
			) }

			{ pagination && <TablePagination { ...pagination } /> }

			<ConfirmModal
				open={ !! deleteTarget }
				title={ __( 'Delete rule' ) }
				destructive
				confirmLabel={ __( 'Delete' ) }
				onConfirm={ handleDelete }
				onCancel={ () => setDeleteTarget( null ) }
			>
				{ __( 'Are you sure you want to remove this rule?' ) }
			</ConfirmModal>
		</PageCard>
	);
};

export default CacheRulesList;
