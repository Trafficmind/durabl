import { __ } from 'lib/i18n';
import { Select } from 'components/Select';
import { Button } from 'components/Button';
import { CheckLucideIcon } from 'assets/icons';
import { FILTER_DEFS, FILTER_ORDER } from '../../constants';
import { useFiltersPanel } from '../../hooks/useFiltersPanel';
import s from './styles.module.css';

const INPUT_TYPE = { number: 'number', datetime: 'datetime-local' };

/**
 * Live Traffic filter panel (mirrors the dashboard/crawl-control Filters
 * dropdown): one labelled control per filter, drafts applied on Apply or on
 * Enter in a field (a form).
 *
 * @param {Object}   props
 * @param {Object}   props.applied last-applied filters (prefills the fields)
 * @param {Function} props.onApply `( filters ) => void`
 * @param {Function} props.onClose closes the panel
 */
export const FiltersPanel = ( { applied, onApply, onClose } ) => {
	const { draft, patch, handleReset, handleApply } = useFiltersPanel( {
		applied,
		onApply,
		onClose,
	} );

	return (
		<form
			className={ s.filtersPanelBody }
			noValidate
			onSubmit={ handleApply }
		>
			<div className={ s.filtersGrid }>
				{ FILTER_ORDER.map( ( key ) => {
					const def = FILTER_DEFS[ key ];
					const inputId = `tm-lt-filter-${ key }`;
					return (
						<div key={ key } className={ s.filterField }>
							<label
								className={ s.filterFieldLabel }
								htmlFor={ inputId }
							>
								{ def.label }
							</label>
							{ def.kind === 'select' ? (
								<Select
									options={ [
										{ value: '', label: __( 'Any' ) },
										...def.options,
									] }
									value={ draft[ key ] }
									onChange={ ( v ) => patch( key, v ) }
								/>
							) : (
								<input
									id={ inputId }
									type={ INPUT_TYPE[ def.kind ] || 'text' }
									className={ s.filterInput }
									placeholder={ def.placeholder || '' }
									value={ draft[ key ] }
									onChange={ ( e ) =>
										patch( key, e.target.value )
									}
								/>
							) }
						</div>
					);
				} ) }
			</div>
			<div className={ s.filterActions }>
				<Button variant="secondary" onClick={ handleReset }>
					{ __( 'Reset' ) }
				</Button>
				<Button
					type="submit"
					icon={ <CheckLucideIcon strokeWidth={ 1.95 } /> }
				>
					{ __( 'Apply' ) }
				</Button>
			</div>
		</form>
	);
};
