CHANGELOG
=========

8.3
---

 * Add `NameConverterInterface` and `SnakeCaseNameConverter`
 * Add a `$nameConverter` argument to `JsonStreamWriter::create()` and `JsonStreamReader::create()`
 * Add a `name_converter` configuration option to convert the streamed names of the properties, with a converter of this component or of the Serializer

8.2
---

 * Deprecate the `JsonStreamWriter` and `JsonStreamReader` autowiring aliases, use `StreamWriterInterface` and `StreamReaderInterface` instead
 * Add `JsonStreamerBundle`, which provides the `json_streamer` configuration and the services previously provided by `FrameworkBundle` under `framework.json_streamer`
 * Add `BcMathNumberValueObjectTransformer`, `GmpNumberValueObjectTransformer`, `UuidValueObjectTransformer` and `UlidValueObjectTransformer` to stream `BcMath\Number`, `GMP`, `Uuid` and `Ulid` value objects
 * Add a `cache_variant` option that partitions the generated code cache, so a custom property metadata loader can produce several payload shapes for the same PHP type
 * Add a `uid_format` option to control the written UID representation

8.1
---

 * Add `DateTimeZone` value object support with `DateTimeZoneValueObjectTransformer`
 * Add `DateInterval` value object support with `DateIntervalValueObjectTransformer`
 * Add timezone support to `DateTimeValueObjectTransformer`
 * Add value object support
 * Deprecate `DateTimeTypePropertyMetadataLoader` (both Read and Write), date times are handled as value objects
 * Deprecate `DateTimeToStringValueTransformer` and `StringToDateTimeValueTransformer`, use `DateTimeValueObjectTransformer` instead
 * Deprecate `ValueTransformerInterface`, use `PropertyValueTransformerInterface` instead
 * Add `$defaultOptions` to `JsonStreamReader` and `JsonStreamWriter`
 * Reject JSON inputs reaching `Lexer::MAX_DEPTH` consistently with `json_decode()`

8.0
---

 * Remove `$streamToNativeValueTransformers` from `PropertyMetadata`

7.4
---

 * The component is not marked as `@experimental` anymore
 * Remove `nikic/php-parser` dependency
 * Add `_current_object` to the context passed to value transformers during write operations
 * Add `include_null_properties` option to encode the properties with `null` value
 * Add synthetic properties support
 * Deprecate `PropertyMetadata::$streamToNativeValueTransformers`, use `PropertyMetadata::$valueTransformers` instead
 * Deprecate `PropertyMetadata::getNativeToStreamValueTransformer()` and `PropertyMetadata::getStreamToNativeValueTransformers()`, use `PropertyMetadata::getValueTransformers()` instead
 * Deprecate `PropertyMetadata::withNativeToStreamValueTransformers()` and `PropertyMetadata::withStreamToNativeValueTransformers()`, use `PropertyMetadata::withValueTransformers()` instead
 * Deprecate `PropertyMetadata::withAdditionalNativeToStreamValueTransformer()` and `PropertyMetadata::withAdditionalStreamToNativeValueTransformer`, use `PropertyMetadata::withAdditionalValueTransformer()` instead

7.3
---

 * Introduce the component as experimental
