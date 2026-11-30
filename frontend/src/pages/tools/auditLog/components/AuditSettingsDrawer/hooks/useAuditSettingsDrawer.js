import { useEffect, useState } from '@wordpress/element';
import { DEFAULT_LOG_MODE, DEFAULT_RETENTION_DAYS } from 'lib/auditLog';
import {
	useAuditSettingsQuery,
	useSaveAuditSettingsMutation,
} from '../../../hooks/useAuditLogApi';

/**
 * Business hook for the Audit log settings drawer: the chosen mode and
 * retention period as a draft, seeded from the stored ones each time the
 * drawer opens, and whether the platform keeps the log (`history`). Save
 * stores them and closes the drawer; Cancel drops them.
 *
 * @param {Object}   props
 * @param {boolean}  props.open    the drawer is open
 * @param {Function} props.onClose closes it
 */
export const useAuditSettingsDrawer = ( { open, onClose } ) => {
	const query = useAuditSettingsQuery();
	const save = useSaveAuditSettingsMutation();
	const stored = query.data?.mode;
	const storedRetention = query.data?.retention_days;
	const ready = undefined !== stored;
	const [ mode, setMode ] = useState( stored ?? DEFAULT_LOG_MODE );
	const [ retention, setRetention ] = useState(
		storedRetention ?? DEFAULT_RETENTION_DAYS
	);

	// A fresh draft on every opening, and once the stored settings are read.
	useEffect( () => {
		if ( open && undefined !== stored ) {
			setMode( stored );
			setRetention( storedRetention ?? DEFAULT_RETENTION_DAYS );
		}
	}, [ open, stored, storedRetention ] );

	return {
		ready,
		mode,
		setMode,
		retention,
		setRetention,
		history: query.data?.history,
		canSave:
			ready &&
			( mode !== stored || retention !== storedRetention ) &&
			! save.isPending,
		saving: save.isPending,
		handleSave: () =>
			save.mutate(
				{ mode, retention_days: retention },
				{ onSuccess: () => onClose() }
			),
	};
};
