import { __ } from 'lib/i18n';

import { ConfirmModal } from 'components/ConfirmModal';
import { CountryRulesNotice } from '../common/CountryRulesNotice';
import { AccessRulesTable } from './components/AccessRulesTable';
import CreateAccessRuleForm from './components/CreateAccessRuleForm';
import { useIPAccessRulesList } from './hooks/useIPAccessRulesList';

const Advanced = () => {
	const list = useIPAccessRulesList();
	const {
		deleteTarget,
		isDeleting,
		cancelDelete,
		confirmDelete,
		isCreating,
		closeCreate,
		listsCountryRules,
	} = list;

	return (
		<>
			<ConfirmModal
				open={ !! deleteTarget }
				title={ __( 'Delete rule' ) }
				destructive
				confirmLabel={ __( 'Delete' ) }
				cancelLabel={ __( 'Cancel' ) }
				onConfirm={ confirmDelete }
				onCancel={ cancelDelete }
				busy={ isDeleting }
			>
				{ __( 'Are you sure you want to delete this rule?' ) }
			</ConfirmModal>

			{ listsCountryRules && <CountryRulesNotice /> }

			<AccessRulesTable { ...list } />

			{ /* Mounted only while open, so the draft resets between opens. */ }
			{ isCreating && (
				<CreateAccessRuleForm
					open
					onRuleCreated={ closeCreate }
					onClose={ closeCreate }
				/>
			) }
		</>
	);
};

export default Advanced;
