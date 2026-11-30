import { __ } from 'lib/i18n';

import { Drawer } from 'components/Drawer';
import { ConfirmModal } from 'components/ConfirmModal';
import RateLimitsTable from './components/RateLimitsTable';
import EditRateLimitRule, {
	EDITOR_TITLE,
} from './components/EditRateLimitRule/EditRateLimitRule';
import { useRateLimits } from './hooks/useRateLimits';
import editorStyles from '../common/ruleEditor.module.css';

const EDITOR_WIDTH = 680;

const RateLimiting = () => {
	const list = useRateLimits();
	const {
		deleteTarget,
		cancelDelete,
		confirmDelete,
		isCreating,
		editingId,
		editingRule,
		closeEdit,
		closeCreate,
	} = list;

	const drawerOpen = isCreating || !! editingId;
	const closeDrawer = isCreating ? closeCreate : closeEdit;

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
			>
				{ __(
					'Are you sure you want to delete this rate limit rule?'
				) }
			</ConfirmModal>

			<RateLimitsTable { ...list } />

			<Drawer
				open={ drawerOpen }
				onClose={ closeDrawer }
				title={ EDITOR_TITLE[ isCreating ? 'create' : 'edit' ] }
				spacious
				className={ editorStyles.drawer }
				// 680px in the design (Figma 10595:222090) at any screen width; a
				// narrower screen still caps it at its own width.
				minWidth={ EDITOR_WIDTH }
				maxWidth={ EDITOR_WIDTH }
			>
				{ ( isCreating || editingRule ) && (
					<EditRateLimitRule
						key={ isCreating ? 'create' : editingId }
						rule={ isCreating ? undefined : editingRule }
						isCreating={ isCreating }
						onClose={ closeDrawer }
					/>
				) }
			</Drawer>
		</>
	);
};

export default RateLimiting;
