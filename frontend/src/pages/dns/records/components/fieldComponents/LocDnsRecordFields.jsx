import { __ } from 'lib/i18n';
import NumericDnsRecordField from './NumericDnsRecordField';
import SelectDnsRecordField from './SelectDnsRecordField';
import fields from './fields.module.css';

const LocDnsRecordFields = ( { form, errors, updateField } ) => (
	<>
		<div className={ fields.group }>
			<span className={ fields.groupTitle }>
				{ __( 'Set latitude' ) }
			</span>
			<div className={ fields.grid2 }>
				<NumericDnsRecordField
					fieldName="lat_degrees"
					controlId="formLatDegrees"
					value={ form.lat_degrees ?? '' }
					onChange={ ( val ) => updateField( 'lat_degrees', val ) }
					isInvalid={ !! errors.lat_degrees }
					errorMessage={ errors.lat_degrees }
				/>
				<NumericDnsRecordField
					fieldName="lat_minutes"
					controlId="formLatMinutes"
					value={ form.lat_minutes ?? '' }
					onChange={ ( val ) => updateField( 'lat_minutes', val ) }
					isInvalid={ !! errors.lat_minutes }
					errorMessage={ errors.lat_minutes }
				/>
				<NumericDnsRecordField
					fieldName="lat_seconds"
					controlId="formLatSeconds"
					value={ form.lat_seconds ?? '' }
					onChange={ ( val ) => updateField( 'lat_seconds', val ) }
					isInvalid={ !! errors.lat_seconds }
					errorMessage={ errors.lat_seconds }
				/>
				<SelectDnsRecordField
					fieldName="lat_direction"
					value={ form.lat_direction ?? 'N' }
					onChange={ ( val ) => updateField( 'lat_direction', val ) }
				/>
			</div>
		</div>

		<div className={ fields.group }>
			<span className={ fields.groupTitle }>
				{ __( 'Set longitude' ) }
			</span>
			<div className={ fields.grid2 }>
				<NumericDnsRecordField
					fieldName="long_degrees"
					controlId="formLongDegrees"
					value={ form.long_degrees ?? '' }
					onChange={ ( val ) => updateField( 'long_degrees', val ) }
					isInvalid={ !! errors.long_degrees }
					errorMessage={ errors.long_degrees }
				/>
				<NumericDnsRecordField
					fieldName="long_minutes"
					controlId="formLongMinutes"
					value={ form.long_minutes ?? '' }
					onChange={ ( val ) => updateField( 'long_minutes', val ) }
					isInvalid={ !! errors.long_minutes }
					errorMessage={ errors.long_minutes }
				/>
				<NumericDnsRecordField
					fieldName="long_seconds"
					controlId="formLongSeconds"
					value={ form.long_seconds ?? '' }
					onChange={ ( val ) => updateField( 'long_seconds', val ) }
					isInvalid={ !! errors.long_seconds }
					errorMessage={ errors.long_seconds }
				/>
				<SelectDnsRecordField
					fieldName="long_direction"
					value={ form.long_direction ?? 'E' }
					onChange={ ( val ) => updateField( 'long_direction', val ) }
				/>
			</div>
		</div>

		<div className={ fields.group }>
			<span className={ fields.groupTitle }>
				{ __( 'Precision (in meters)' ) }
			</span>
			<div className={ fields.grid2 }>
				<NumericDnsRecordField
					fieldName="precision_horz"
					controlId="formPrecisionHorz"
					value={ form.precision_horz ?? '' }
					onChange={ ( val ) => updateField( 'precision_horz', val ) }
					isInvalid={ !! errors.precision_horz }
					errorMessage={ errors.precision_horz }
				/>
				<NumericDnsRecordField
					fieldName="precision_vert"
					controlId="formPrecisionVert"
					value={ form.precision_vert ?? '' }
					onChange={ ( val ) => updateField( 'precision_vert', val ) }
					isInvalid={ !! errors.precision_vert }
					errorMessage={ errors.precision_vert }
				/>
				<NumericDnsRecordField
					fieldName="altitude"
					controlId="formAltitude"
					value={ form.altitude ?? '' }
					onChange={ ( val ) => updateField( 'altitude', val ) }
					isInvalid={ !! errors.altitude }
					errorMessage={ errors.altitude }
				/>
				<NumericDnsRecordField
					fieldName="size"
					controlId="formSize"
					value={ form.size ?? '' }
					onChange={ ( val ) => updateField( 'size', val ) }
					isInvalid={ !! errors.size }
					errorMessage={ errors.size }
				/>
			</div>
		</div>
	</>
);

export default LocDnsRecordFields;
