CHANGELOG
=========

8.3
---

 * Add the `#[JsonSchemaFile]` attribute to add the keywords of a JSON file to the schema of a property or a parameter
 * Add the `#[JsonSchemaFragment]` attribute and `SchemaFragmentProviderInterface` to add keywords computed at runtime to the schema of a property or a parameter
 * Describe more Validator constraints in `ValidatorPropertySchemaEnricher`
 * Add `Dialect::wrapReferenceSiblings()`
 * Add `ParameterSchemaEnricherInterface` to refine the schema of function parameters, tagged `json_schema.parameter_schema_enricher`

8.2
---

 * Add the component as experimental
