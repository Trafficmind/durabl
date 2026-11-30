import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { Settings2Icon } from 'assets/icons';
import { FiltersToggle } from 'components/FiltersToggle';
import { Toggle } from 'components/Toggle';

import styles from './styles.module.css';

/**
 * "Quick settings" header button (Figma): a page's zone-wide switches in a
 * dropdown, with the number switched on in the button. The keyboard works the
 * panel as a menu (`FiltersToggle`'s `menu`): Enter, Space or ↓ open it on the
 * first switch, the arrows walk the switches and links, Tab closes it.
 * Crawl Control Overview and Analytics Overview each pass their own rows.
 *
 * @param {Object} props
 * @param {Array}  props.rows `{ key, title, description, note?, toggle?, link? }[]` —
 *                            `note` adds a line under the description (Analytics'
 *                            pending-edge note, `lib/pendingEdge`); `toggle` is `{ active, disabled, onToggle, label,
 *                            unknown?, disabledLookDelayed? }` (counted in the button; `unknown` while
 *                            its value has not been read — the Toggle's neutral
 *                            state, never counted; its description turns dark
 *                            while on; `disabledLookDelayed` the Toggle's);
 *                            `link` is `{ label, href }`,
 *                            shown instead (e.g. DNS records' "Manage")
 */
export const QuickSettings = ( { rows } ) => {
	const activeCount = rows.filter(
		( row ) => row.toggle?.active && ! row.toggle?.unknown
	).length;

	return (
		<FiltersToggle
			className={ styles.toggle }
			icon={ <Settings2Icon /> }
			label={ __( 'Quick settings' ) }
			badge={
				activeCount > 0 && (
					<span className={ styles.count }>{ activeCount }</span>
				)
			}
			align="center"
			menu
			panelWidth={ 460 }
			panelPadding="16px 0 0"
			panelClassName={ styles.panel }
		>
			<div className={ styles.head }>
				<span className={ styles.title }>
					{ __( 'Quick settings' ) }
				</span>
			</div>
			<ul className={ styles.rows }>
				{ rows.map( ( row ) => (
					<li
						key={ row.key }
						className={ classNames(
							styles.row,
							( row.link ||
								( row.toggle && ! row.toggle.disabled ) ) &&
								styles.rowInteractive
						) }
						onClick={
							row.toggle && ! row.toggle.disabled
								? ( event ) =>
										! event.currentTarget.ownerDocument.defaultView
											.getSelection()
											.toString() &&
										row.toggle.onToggle( event )
								: undefined
						}
						onMouseDown={
							row.toggle && ! row.toggle.disabled
								? ( event ) =>
										event.detail > 1 &&
										event.preventDefault()
								: undefined
						}
						data-switch-row={
							row.toggle && ! row.toggle.disabled ? '' : undefined
						}
					>
						<span className={ styles.text }>
							<span className={ styles.rowTitle }>
								{ row.title }
							</span>
							<span
								className={ classNames(
									styles.rowDescription,
									row.toggle?.active &&
										! row.toggle?.unknown &&
										styles.rowDescriptionActive
								) }
							>
								{ row.description }
							</span>
							{ row.note && (
								<span className={ styles.rowNote }>
									{ row.note }
								</span>
							) }
						</span>
						{ row.toggle ? (
							<Toggle
								active={ row.toggle.active }
								unknown={ !! row.toggle.unknown }
								disabled={ row.toggle.disabled }
								disabledLookDelayed={
									row.toggle.disabledLookDelayed
								}
								label={ row.toggle.label }
							/>
						) : (
							row.link && (
								<a
									className={ styles.action }
									href={ row.link.href }
								>
									{ row.link.label }
								</a>
							)
						) }
					</li>
				) ) }
			</ul>
		</FiltersToggle>
	);
};
