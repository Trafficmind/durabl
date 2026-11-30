import { __, sprintf } from 'lib/i18n';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { NoData } from 'components/NoData';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { SearchInput } from 'components/SearchInput';
import { SettingRows } from 'components/SettingRows';
import { TablePagination } from 'components/TablePagination';
import { Toggle } from 'components/Toggle';
import { PencilLucideIcon, PlusLucideIcon, Trash2Icon } from 'assets/icons';
import { boardStroke } from '../../../lib/iconStroke';
import { ExclusionRuleDrawer } from '../ExclusionRuleDrawer';
import { useExclusionRules } from './hooks/useExclusionRules';
import styles from './styles.module.css';

// The row menu's 20px icons at the board's 1.3px line (Figma 10595:71867).
const MENU_ICON_STROKE = boardStroke( 20 );

/**
 * Tools → Settings, the exclusion rules beside Live Traffic's recording
 * settings (Tools design, Tools-Settings board): requests matching a rule are
 * not recorded.
 */
export const ExclusionRules = () => {
	const {
		rules,
		loaded,
		search,
		setSearch,
		pagination,
		drawerOpen,
		editedRule,
		saving,
		refused,
		drawerFormRef,
		focusDrawerInvalid,
		openCreate,
		closeDrawer,
		saveRule,
		deletingRule,
		deletingName,
		deleting,
		cancelDelete,
		confirmDelete,
	} = useExclusionRules();

	return (
		<div className={ styles.panel }>
			<div className={ styles.head }>
				<div className={ styles.headText }>
					<span className={ styles.title }>
						{ __( 'Exclusion rules' ) }
					</span>
					<span className={ styles.subtitle }>
						{ __(
							'Requests matching these rules are excluded from logs'
						) }
					</span>
				</div>
				<Button
					size="lg"
					icon={ <PlusLucideIcon size={ 20 } /> }
					onClick={ openCreate }
				>
					{ __( 'Create rule' ) }
				</Button>
			</div>

			<SearchInput
				value={ search }
				onChange={ setSearch }
				placeholder={ __( 'Search rules' ) }
				iconPosition="leading"
				size="lg"
			/>

			{ rules.length ? (
				<SettingRows
					ruleAbove
					rows={ rules.map( ( rule ) => ( {
						key: rule.key,
						title: rule.title,
						description: rule.description,
						active: rule.enabled,
						onClick: rule.onToggle,
						leading: (
							<Toggle
								active={ rule.enabled }
								onClick={ rule.onToggle }
								label={ rule.title }
							/>
						),
						control: (
							<span className={ styles.control }>
								<span className={ styles.count }>
									{ rule.excludedText }
								</span>
								<RowActionsMenu
									label={ __( 'Rule actions' ) }
									hug
									items={ [
										{
											key: 'edit',
											label: __( 'Edit' ),
											icon: (
												<PencilLucideIcon
													size={ 20 }
													strokeWidth={
														MENU_ICON_STROKE
													}
												/>
											),
											onClick: rule.onEdit,
										},
										{
											key: 'delete',
											label: __( 'Delete' ),
											icon: (
												<Trash2Icon
													size={ 20 }
													strokeWidth={
														MENU_ICON_STROKE
													}
												/>
											),
											onClick: rule.onDelete,
										},
									] }
								/>
							</span>
						),
					} ) ) }
				/>
			) : (
				loaded && (
					<NoData
						label={
							search
								? __( 'No rules match your search' )
								: __( 'No exclusion rules yet' )
						}
					/>
				)
			) }

			{ pagination.show && (
				<TablePagination
					rangeStart={ pagination.rangeStart }
					rangeEnd={ pagination.rangeEnd }
					total={ pagination.total }
					canGoPrev={ pagination.canGoPrev }
					canGoNext={ pagination.canGoNext }
					onPrev={ pagination.onPrev }
					onNext={ pagination.onNext }
				/>
			) }

			{ /* Mounted only while open, so every rule starts from its own values. */ }
			{ drawerOpen && (
				<ExclusionRuleDrawer
					rule={ editedRule }
					saving={ saving }
					refused={ refused }
					formRef={ drawerFormRef }
					focusInvalid={ focusDrawerInvalid }
					onSave={ saveRule }
					onClose={ closeDrawer }
				/>
			) }

			<ConfirmModal
				open={ null !== deletingRule }
				title={ __( 'Delete rule?' ) }
				confirmLabel={ __( 'Delete rule' ) }
				destructive
				busy={ deleting }
				onConfirm={ confirmDelete }
				onCancel={ cancelDelete }
			>
				{ /* `destructive` adds the "cannot be undone" line itself. */ }
				{ sprintf(
					/* translators: %s: the name of the rule. */
					__(
						'Requests matching “%s” will be recorded in Live Traffic again'
					),
					deletingName
				) }
			</ConfirmModal>
		</div>
	);
};
