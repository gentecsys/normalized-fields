import { FormToggle } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import {
	applyRestProfile,
	hasRestProfile,
	restProfile,
} from './restProfileHelpers';
import { aiProfile, applyAiExclude } from '../ai/aiSettingsHelpers';

/**
 * Every field that can be exposed, depth first, with its path in the tree.
 *
 * @param {Array}    fields Fields at one level.
 * @param {number[]} parent Path of the level.
 * @param {number}   depth  Nesting depth.
 * @return {Array<{field: Object, path: number[], depth: number}>} Flat list.
 */
function exposable( fields, parent = [], depth = 0 ) {
	return fields.flatMap( ( field, i ) => {
		const path = [ ...parent, i ];
		const own = hasRestProfile( field.type )
			? [ { field, path, depth } ]
			: [];
		return [
			...own,
			...exposable( field.sub_fields ?? [], path, depth + 1 ),
		];
	} );
}

/**
 * REST card of the builder's side column: per field, whether it is in REST responses and whether REST can filter by it.
 *
 * @param {Object}                                    props          Props.
 * @param {Array}                                     props.fields   The collection's field tree.
 * @param {(path: number[], changes: Object) => void} props.onChange Receives a field path and a partial field.
 */
export default function RestCard( { fields, onChange } ) {
	const rows = exposable( fields );
	if ( rows.length === 0 ) {
		return (
			<p className="nfields-muted">
				{ __(
					'Add fields to choose which ones REST returns.',
					'normalized-fields'
				) }
			</p>
		);
	}
	return (
		<>
			<p className="nfields-muted nfields-rest__intro">
				{ __(
					'Fields are left out of REST responses unless shown. Filterable lets REST filter, sort and facet by the field; it needs Show. Keep from AI stops AI features from reading or filling the field; passwords, users and emails are always kept out.',
					'normalized-fields'
				) }
			</p>
			<p className="nfields-muted nfields-rest__intro">
				{ __(
					'Shown fields can also fill blocks: in the block editor, select a Paragraph, Heading, Button or Image block and connect it to an NF field under Attributes in the block settings. Only shown fields are offered there.',
					'normalized-fields'
				) }
			</p>
			<table className="nfields-rest">
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Field', 'normalized-fields' ) }
						</th>
						<th scope="col" className="nfields-rest__flag">
							{ __( 'Show', 'normalized-fields' ) }
						</th>
						<th scope="col" className="nfields-rest__flag">
							{ __( 'Filterable', 'normalized-fields' ) }
						</th>
						<th scope="col" className="nfields-rest__flag">
							{ __( 'Keep from AI', 'normalized-fields' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( { field, path, depth } ) => {
						const { exposed, filterable } = restProfile( field );
						const ai = aiProfile( field );
						const label =
							field.label ||
							field.name ||
							__( '(no label)', 'normalized-fields' );
						return (
							<tr key={ field.key }>
								<th
									scope="row"
									className="nfields-rest__field"
									style={ {
										paddingInlineStart: depth * 14,
									} }
								>
									<span className="nfields-rest__label">
										{ label }
									</span>
									{ field.key && (
										<code className="nfields-rest__name">
											{ field.key }
										</code>
									) }
								</th>
								<td className="nfields-rest__flag">
									<FormToggle
										checked={ exposed }
										aria-label={ sprintf(
											/* translators: %s: field label. */
											__(
												'Show %s in REST',
												'normalized-fields'
											),
											label
										) }
										onChange={ () =>
											onChange(
												path,
												applyRestProfile( field, {
													exposed: ! exposed,
												} )
											)
										}
									/>
								</td>
								<td className="nfields-rest__flag">
									<FormToggle
										checked={ filterable }
										disabled={ ! exposed }
										aria-label={ sprintf(
											/* translators: %s: field label. */
											__(
												'%s filterable in REST',
												'normalized-fields'
											),
											label
										) }
										onChange={ () =>
											onChange(
												path,
												applyRestProfile( field, {
													filterable: ! filterable,
												} )
											)
										}
									/>
								</td>
								<td className="nfields-rest__flag">
									<FormToggle
										checked={ ai.excluded }
										disabled={ ai.blocked }
										aria-label={ sprintf(
											/* translators: %s: field label. */
											__(
												'Keep %s from AI',
												'normalized-fields'
											),
											label
										) }
										onChange={ () =>
											onChange(
												path,
												applyAiExclude( ! ai.excluded )
											)
										}
									/>
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
		</>
	);
}
