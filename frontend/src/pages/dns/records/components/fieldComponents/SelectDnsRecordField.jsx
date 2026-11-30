import { Select } from 'components/Select';
import { SELECT_FIELD_CONFIG_BY_NAME } from '../../constants';
import fields from './fields.module.css';

const SelectDnsRecordField = ( {
	fieldName,
	value = '',
	onChange,
	disabled = false,
} ) => {
	const config = SELECT_FIELD_CONFIG_BY_NAME[ fieldName ];
	if ( ! config ) {
		return null;
	}

	const options = config.options.map( ( [ , opt ] ) => ( {
		value: opt.value,
		label: opt.label,
	} ) );

	return (
		<div className={ fields.field }>
			<span className={ fields.label }>{ config.label }</span>
			<Select
				options={ options }
				value={ value }
				onChange={ onChange }
				disabled={ disabled }
				size="lg"
			/>
		</div>
	);
};

export default SelectDnsRecordField;
