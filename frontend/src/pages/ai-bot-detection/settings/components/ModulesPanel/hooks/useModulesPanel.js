import { useCallback } from '@wordpress/element';

/**
 * Business hook for the Modules panel: whether fields are editable (only in
 * "custom" mode) and a partial-update helper over one module in the draft.
 * @param {Object}   root0
 * @param {Object}   root0.form
 * @param {Function} root0.setForm
 */
export const useModulesPanel = ( { form, setForm } ) => {
	const isCustomMode = form.mode === 'custom';

	const onModuleChange = useCallback(
		( code, changes ) =>
			setForm( ( prev ) => ( {
				...prev,
				modules: prev.modules.map( ( item ) =>
					item.code === code ? { ...item, ...changes } : item
				),
			} ) ),
		[ setForm ]
	);

	return { modules: form.modules, isCustomMode, onModuleChange };
};
