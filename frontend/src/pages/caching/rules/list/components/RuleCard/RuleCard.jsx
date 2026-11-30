import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { Toggle } from 'components/Toggle';
import { SquarePenIcon, Trash2Icon } from 'assets/icons';
import { IconButton } from 'components/IconButton';
import { PageCard } from 'components/PageCard';
import { TruncatedLabel } from 'components/TruncatedLabel';

import { clickableRowProps } from '../../../../../../lib/rowClick';
import styles from './styles.module.css';

/**
 * One tile of the rules grid (Figma 3202:11497): a flat bordered card with the
 * name + match summary and the enable toggle above a line, then the
 * edit/delete actions. The line is the header's own border, inside the
 * padding — not PageCard's full-bleed divider.
 *
 * @param {Object}   props
 * @param {string}   props.name
 * @param {string}   props.summary  human match summary ("All incoming requests", …)
 * @param {boolean}  props.enabled
 * @param {Function} props.onToggle
 * @param {Function} props.onEdit
 * @param {Function} props.onDelete
 */
export const RuleCard = ( {
	name,
	summary,
	enabled,
	onToggle,
	onEdit,
	onDelete,
} ) => (
	<div className={ styles.switchCard } { ...clickableRowProps( onToggle ) }>
		<PageCard
			className={ styles.card }
			headClassName={ styles.head }
			contentClassName={ styles.actions }
			padding="compact"
			surface
			divided={ false }
			// The card's title and subtitle boxes clip; the label filling each
			// is what the hover text measures.
			title={
				name && (
					<TruncatedLabel
						bare
						className={ styles.fill }
						text={ name }
					/>
				)
			}
			subtitle={
				summary && (
					<TruncatedLabel
						bare
						className={ styles.fill }
						text={ summary }
					/>
				)
			}
			titleClassName={ styles.name }
			subtitleClassName={ classNames(
				styles.summary,
				! enabled && styles.summaryOff
			) }
			titleContainerClassName={ styles.text }
			actions={
				<Toggle
					active={ enabled }
					onClick={ onToggle }
					label={ __( 'Enable rule' ) }
				/>
			}
		>
			{ /* Figma draws both glyphs at 20px with a 1.3px stroke (1.56 on
		     lucide's 24-unit grid), and hovers delete with the same neutral
		     wash as edit — no critical tint. */ }
			<IconButton label={ __( 'Edit rule' ) } onClick={ onEdit }>
				<SquarePenIcon size={ 20 } strokeWidth={ 1.56 } />
			</IconButton>
			<IconButton label={ __( 'Delete rule' ) } onClick={ onDelete }>
				<Trash2Icon size={ 20 } strokeWidth={ 1.56 } />
			</IconButton>
		</PageCard>
	</div>
);
