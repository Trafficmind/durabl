import { useMemo, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { Select } from 'components/Select';
import { Button } from 'components/Button';
import { CheckLucideIcon } from 'assets/icons';
import { useCrawlersQuery } from '../../hooks/useCrawlersApi';
import {
	crawlerCategory,
	crawlerCompany,
	crawlerName,
} from 'lib/crawlerCatalogue';
import s from './styles.module.css';

/**
 * Distinct field values → select options, prefixed with an "all" reset entry.
 *
 * The option **value** is the raw catalogue field, because that is what the
 * backend filters on; `labelOf` only decides what is shown, which is why the
 * sort runs on the label rather than the value.
 *
 * @param {Array}    rows     catalogue rows.
 * @param {string}   field    the row field the option value comes from.
 * @param {string}   allLabel label of the leading "all" reset entry.
 * @param {Function} labelOf  `( row ) => string` display label for a row.
 * @return {Array} `{ value, label }` options.
 */
const toOptions = ( rows, field, allLabel, labelOf ) => {
	const seen = new Map();

	rows.forEach( ( row ) => {
		const value = row[ field ];
		if ( value && ! seen.has( value ) ) {
			seen.set( value, labelOf( row ) );
		}
	} );

	return [
		{ value: '', label: allLabel },
		...[ ...seen.entries() ]
			.map( ( [ value, label ] ) => ( { value, label } ) )
			.sort( ( a, b ) => a.label.localeCompare( b.label ) ),
	];
};

/**
 * Crawl Control header filter panel (mirrors the dashboard's Crawl Control
 * filters): crawler / operator / category selects + Reset / Apply. Rendered
 * inside the shared PageHeader's Filters dropdown.
 *
 * @param {Object}   props
 * @param {string}   props.period  active period (drives the options source)
 * @param {Object}   props.applied last-applied filters (prefills the selects)
 * @param {Function} props.onApply `( { crawler, company, category } ) => void`
 * @param {Function} props.onClose closes the panel
 */
export const HeaderFilters = ( { period, applied, onApply, onClose } ) => {
	const { data } = useCrawlersQuery( { period } );
	const crawlers = useMemo(
		() => ( Array.isArray( data?.data ) ? data.data : [] ),
		[ data ]
	);

	const [ crawler, setCrawler ] = useState( applied?.crawler ?? '' );
	const [ company, setCompany ] = useState( applied?.company ?? '' );
	const [ category, setCategory ] = useState( applied?.category ?? '' );

	const crawlerOptions = useMemo(
		() => toOptions( crawlers, 'name', __( 'All Crawlers' ), crawlerName ),
		[ crawlers ]
	);
	const companyOptions = useMemo(
		() =>
			toOptions(
				crawlers,
				'company',
				__( 'All Operators' ),
				crawlerCompany
			),
		[ crawlers ]
	);
	const categoryOptions = useMemo(
		() =>
			toOptions(
				crawlers,
				'category',
				__( 'All Categories' ),
				crawlerCategory
			),
		[ crawlers ]
	);

	const handleReset = () => {
		setCrawler( '' );
		setCompany( '' );
		setCategory( '' );
		onApply( { crawler: '', company: '', category: '' } );
		onClose();
	};

	const handleApply = () => {
		onApply( { crawler, company, category } );
		onClose();
	};

	return (
		<div className={ s.panel }>
			<div className={ s.row }>
				<Select
					className={ s.select }
					options={ crawlerOptions }
					value={ crawler }
					onChange={ setCrawler }
				/>
				<Select
					className={ s.select }
					options={ companyOptions }
					value={ company }
					onChange={ setCompany }
				/>
				<Select
					className={ s.select }
					options={ categoryOptions }
					value={ category }
					onChange={ setCategory }
				/>
			</div>
			<div className={ s.actions }>
				<Button variant="secondary" onClick={ handleReset }>
					{ __( 'Reset' ) }
				</Button>
				<Button
					icon={ <CheckLucideIcon strokeWidth={ 1.95 } /> }
					onClick={ handleApply }
				>
					{ __( 'Apply' ) }
				</Button>
			</div>
		</div>
	);
};
