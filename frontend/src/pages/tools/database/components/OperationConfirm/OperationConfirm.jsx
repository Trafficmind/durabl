import { ConfirmModal } from 'components/ConfirmModal';

/**
 * The confirmation every database action on this tab goes through (Delete,
 * Restore, Replace, Undo, Restore backup) — the shared `ConfirmModal`, fed a
 * view its card's hook builds: the question, what will happen line by line, and
 * how the confirm button reads.
 *
 * @param {Object} props
 * @param {Object} props.confirm `{ open, title, body[], confirmLabel, destructive?,
 *                               confirmVariant?, busy, onConfirm, onCancel }`
 */
export const OperationConfirm = ( { confirm } ) => (
	<ConfirmModal
		open={ confirm.open }
		title={ confirm.title }
		confirmLabel={ confirm.confirmLabel }
		destructive={ confirm.destructive }
		confirmVariant={ confirm.confirmVariant }
		busy={ confirm.busy }
		maxWidth={ 440 }
		onConfirm={ confirm.onConfirm }
		onCancel={ confirm.onCancel }
	>
		{ confirm.body.map( ( line ) => (
			<span key={ line }>{ line }</span>
		) ) }
	</ConfirmModal>
);
