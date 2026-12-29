---
name: public-api
description: >
  Name, change, deprecate or remove public API without breaking users, in any
  project that follows the Symfony backward compatibility promise. Covers what
  a minor version may change, the upgrade path of each kind of change, the
  duties of a deprecation, and the naming conventions. Use when a change adds,
  removes, renames, moves or retypes a class, interface, method, argument,
  constant, property, config option or service, changes a default value, makes
  something final or internal, or removes deprecated code in a major version.
  Use it also when the user only says "deprecate X" or "replace X with Y", and
  when reviewing such a change.
---

# Changing public API

The Symfony projects follow the [backward compatibility promise](https://symfony.com/doc/current/contributing/code/bc.html). A minor version never breaks code that calls, implements or extends the public API. A change that would break it takes two steps:

1. In a minor version, add the new way and deprecate the old way. The old way keeps working, with the same results.
2. In the next major version, remove the old way and its compatibility code.

The project decides the details, such as the target branch, the files to update and the tools to run. Read its AGENTS.md and its own skills first. When they disagree with this skill, the project wins.

## What a minor version may change

These are outside the promise, so they can change freely:

- code tagged `@internal`, and anything in a `Tests` namespace;
- code tagged `@experimental`, but the CHANGELOG must explain each break and how to upgrade. In symfony/symfony, a feature stays experimental for one minor version, and never starts in an LTS version;
- a project before its `1.0`, within the rules that the project sets;
- a break that is the only way to fix a security issue.

The rest is covered, protected members included. The table gives the common cases. The page linked above has the complete list.

| Element | Allowed | Needs an upgrade path |
| --- | --- | --- |
| Class | Add an interface. Change the parent, when the old parent stays an ancestor. | Remove, rename, make `final` or `abstract`, remove an interface. |
| Public or protected member | Add it. Move it to a parent class. | Remove, rename, reduce its visibility, make it `final`, make a protected member public, switch between static and non-static. |
| Method signature | Rename an argument whose name is not covered. Remove the last optional arguments. Remove the `void` return type. | Add an argument, even an optional one. Add, change or remove a type or a default value. |
| Constructor | Add one without required arguments. Add an optional argument at the end. Give a default value to an argument. Remove the type of an argument. | Add a required argument. Change or remove a default value. Add or change a type. |
| Private member | Everything in a class. In a trait, add it or make it more visible. | In a trait, the rest, because the classes that use the trait can call it. |
| Interface | Add a constant. Move a method to a parent interface. Add a parent interface without new methods. | Everything else, adding a method included. |
| Constant | Add it. | Remove or rename it. Change its value when config files or serialized data can contain it. |

A few cases are easy to get wrong:

- Widening the type of an argument breaks the classes that override the method, since PHP rejects their narrower signature. In a minor version, do it only on final code. Removing the type of a constructor argument is also allowed.
- Nobody overrides a final method, so only its callers count. It may gain optional arguments, accept a wider type, or return a narrower one. This applies to the native `final` keyword and to a plain `@final`, but not yet to `@final since ...`.
- Argument names are covered in the constructors of attributes, and in methods tagged with `@arguments-by-name`, `@optional-arguments-by-name` or `@stable-parameter-names`. Never rename those. With the first two tags, a new optional argument can go anywhere after the required ones. With `@optional-arguments-by-name`, a required argument cannot become optional.
- Give a class its first constructor only when every argument is optional. Otherwise `new Foo()` breaks.
- You may change a constant value or add a constructor, but list it in the upgrade notes.
- Public API is more than PHP signatures. Config options, service ids, container parameters, Twig functions and blocks, command names and Stimulus values count too.

## Conventions of a deprecation

- Deprecate only in the next minor version, never in a patch release. New code cannot be introduced already deprecated.
- Use the name of the project and the upcoming minor version in the tag: `@deprecated since Symfony 8.2, use Bar instead`. Symfony UX writes `since Symfony UX 3.10`, and Symfony AI writes `since Symfony AI 1.1`. Name the replacement by its FQCN when it lives in another namespace.
- Trigger the deprecation at runtime. The first argument is the Composer name of the package that contains the code:

  ```php
  trigger_deprecation('symfony/routing', '8.2', 'The "%s()" method is deprecated, use "%s::getBar()" instead.', __METHOD__, self::class);
  ```

- Start the message with what the user did: `The "%s" class is deprecated, ...`, `Passing ... to "%s()" is deprecated, ...`, `Not passing ... is deprecated, ...`, `Implementing "%s" is deprecated, ...`. Say what to do instead, or `without replacement`.
- Trigger only when the user relies on the old way. Code that already moved must not get any notice, and the project itself must not trigger its own deprecations.
- Add `symfony/deprecation-contracts` to the `require` section of the package that calls `trigger_deprecation()` for the first time.
- Use the tag and the trigger rather than the `#[\Deprecated]` attribute, which does nothing before PHP 8.4.

## Upgrade paths

Find the change, and apply its pattern. "Major" says what to do in the next major version.

### Remove a class, a method, a property or a constant

Add the tag. Call `trigger_deprecation()` first in a method, or right after the `use` statements for a class. An interface only needs the tag, since `DebugClassLoader` reports the classes that implement it. Trigger in the code that consumes the implementations.

Major: delete it.

### Move or rename a class

The old name becomes an alias of the new class, not a subclass. With a subclass, the objects that the project creates would fail an `instanceof` check on the old name. Declare the alias at the end of the new file:

```php
// NewName.php
namespace Symfony\Component\Bar;

class NewName
{
    // ...
}

if (!class_exists(\Symfony\Component\Foo\OldName::class, false)) {
    class_alias(NewName::class, \Symfony\Component\Foo\OldName::class);
}
```

The check is needed when the old name comes from another package. An older version of that package can still have the real class, and PHP warns when that class is loaded first. For an interface, use `interface_exists()`.

The old file triggers the deprecation and loads the new class:

```php
// OldName.php
namespace Symfony\Component\Foo;

use Symfony\Component\Bar\NewName;

trigger_deprecation('symfony/foo', '8.2', 'The "%s" class is deprecated, use "%s" instead.', OldName::class, NewName::class);

class_exists(NewName::class);

if (false) {
    /**
     * @deprecated since Symfony 8.2, use Symfony\Component\Bar\NewName instead
     */
    class OldName extends NewName
    {
    }
}
```

The class in `if (false)` is for IDEs, static analysis and the Composer class map. It extends `NewName`. Without that, PHPStan would report undefined methods on code that still uses the old name. When both classes have the same short name, write the full name of the new class instead of importing it.

When users receive objects of the class, never declare the alias in `OldName.php`. PHP doesn't autoload a class for `instanceof` or for a type check. `$new instanceof OldName` would be false, and passing the object to `function (OldName $foo)` would throw a `TypeError`, until something else loads `OldName`.

The alias in `NewName.php` has a cost: the notice is lost when `NewName` loads first. When users create all the objects themselves, call `class_alias()` in `OldName.php` instead, and the notice always triggers.

Major: delete the old file and the alias.

### Add a method to an interface

Announce it with `@method`, and implement it in every class of the project. `DebugClassLoader` reports the other implementations. Check the method before every call that only knows the interface.

```php
/**
 * @method string getProvider() Returns the name of the provider
 */
interface ClientInterface
{
}

$provider = method_exists($client, 'getProvider') ? $client->getProvider() : null;
```

Major: declare the method, and remove the checks.

### Replace a method of an interface

Announce the new method with `@method`, and tag the old one with `@deprecated`. The consumer calls the new method when it exists. Otherwise it triggers and calls the old one:

```php
if (!method_exists($converter, 'convert')) {
    trigger_deprecation('symfony/foo', '8.2', 'Implementing "%s::toResult()" is deprecated, implement "convert()" instead.', get_debug_type($converter));

    return $converter->toResult($result);
}

return $converter->convert($result);
```

Major: declare the new method, and remove the old one and the fallback.

### Remove a method from an interface

The method stays in the interface with `@deprecated`, so users must still implement it. They mark their method with `#[\Deprecated]` to say that it can go away. The consumer skips these implementations, and warns about the others:

```php
if (!(new \ReflectionMethod($store, 'setup'))->getAttributes(\Deprecated::class)) {
    trigger_deprecation('symfony/foo', '8.2', 'Implementing "%s::setup()" is deprecated, add the "#[\Deprecated]" attribute to the method once its logic is moved.', get_debug_type($store));
    $store->setup();
}
```

Major: remove the method from the interface.

### Add an argument to a method

This applies to interfaces and to methods that are not final. The argument must be the last one. Write it as a comment, document it with `@param`, and read it with `func_get_arg()`:

```php
/**
 * @param bool $strict Whether to reject unknown keys
 */
public function load(string $resource/* , bool $strict = false */): array
{
    $strict = 1 < \func_num_args() ? func_get_arg(1) : false;
```

- The fallback keeps the current behavior, even when the future default differs.
- When the argument becomes required, or its future default changes the behavior, trigger a deprecation when it is not passed: `Not passing the "bool $strict" argument to "%s()" is deprecated, ...`.
- `DebugClassLoader` uses the `@param` line to warn the classes that override the method. Add the same line and comment to every override in the project, or their tests report the deprecation.

Major: turn the comment into a real argument. Remove the `func_get_arg()` call, and the `@param` line when it adds nothing to the signature.

### Change a default value

In a constructor or a final method, make the default `null` to detect that nothing was passed, and keep the old value:

```php
public function __construct(?bool $stream = null)
{
    if (null === $stream) {
        trigger_deprecation('symfony/foo', '8.2', 'Not passing the "$stream" argument to "%s()" is deprecated, its default value will change from "false" to "true" in 9.0.', __METHOD__);
    }

    $this->stream = $stream ?? false;
}
```

In a method that can be overridden, leave the signature alone and check `\func_num_args()`, because `?bool` would break the overrides. Do the same when `null` already has a meaning.

Major: set the new default, and remove the check.

### Narrow the type of an argument, or replace an options array

Keep accepting the old value. Detect it, trigger, and convert it to the new form:

```php
public function setTimeout(int|float|null $timeout): void
{
    if (null === $timeout) {
        trigger_deprecation('symfony/foo', '8.2', 'Passing null to "%s()" is deprecated, pass 0 instead.', __METHOD__);
        $timeout = 0;
    }
```

A constructor that moves from an options array to named arguments works the same way. Its first argument accepts `array` as well, and `\is_array()` detects the old form.

Major: narrow the type, and remove the conversion.

### Add or change a return type

Document the future type with `@return`. `DebugClassLoader` then asks the child classes to add it.

Major: add the native type.

### Make something final or internal

Tag it with `@final since Symfony 8.2` or `@internal since Symfony 8.2`. Never add a plain `@final` or the `final` keyword in a minor version. `DebugClassLoader` copies the text after the tag into its message, so keep it short.

Major: use the `final` keyword or a plain `@final`, and a plain `@internal`.

### Stop calling a method that users override

Look for the class that declares the method. When it is not yours, honor the override and trigger:

```php
if (self::class !== (new \ReflectionMethod($this, 'getName'))->class) {
    trigger_deprecation('symfony/foo', '8.2', 'Overriding "%s::getName()" is deprecated, use the "#[AsFoo]" attribute instead.', static::class);
}
```

When the parent class never declared the method, use `method_exists($this, 'getName')` instead.

Major: remove the check and the call.

### Deprecate config, services or Twig functions

Use the API made for each of them. It triggers only when the element is used:

```php
// config option
->scalarNode('api_version')
    ->setDeprecated('symfony/foo-bundle', '8.2', 'The "%path%.%node%" option is deprecated, use "version" instead.')
->end()

// service alias, and container parameter
$container->services()->alias('foo.old', 'foo.new')
    ->deprecate('symfony/foo-bundle', '8.2', 'The "%alias_id%" service is deprecated, use "foo.new" instead.');
$builder->deprecateParameter('foo.old_parameter', 'symfony/foo-bundle', '8.2');

// Twig function or filter, with Twig 3.15 or higher
new TwigFunction('old_name', $callable, ['deprecation_info' => new DeprecatedCallableInfo('symfony/foo', '8.2', 'new_name')]);
```

## Duties

Do all of this in the same pull request:

- Add a line to the CHANGELOG of the package, under the unreleased version: ``Deprecate `Foo::bar()`, use `Foo::baz()` instead``. Start with an imperative verb, and don't end with a period.
- Write the upgrade notes where the project wants them. For example, symfony/symfony repeats the line in the `UPGRADE-X.Y.md` file of the current minor version. symfony/ai only fills `UPGRADE.md` when the code is removed.
- Move the project itself to the replacement, in the other packages, the bridges, the documentation, the examples and the templates.
- Keep a test that uses the old way, with both `#[IgnoreDeprecations]` and `#[Group('legacy')]`. Assert the message and the old behavior. Move the other tests to the new way.
- Run the tests of the packages that depend on the changed one, and look for new deprecations in their output.
- Run the BC checker when the project has one, such as `.github/bc/bc.php` in symfony/ai.

## Removing deprecated code

Deprecated code goes away in a major version only. Delete it with its aliases, its `method_exists()` checks, its `func_get_arg()` calls and its legacy tests. Search for `trigger_deprecation(`, `@deprecated`, `@final since` and `Group('legacy')` to find what is left. Add a line to the CHANGELOG, like ``Remove `Foo::bar()`, use `Foo::baz()` instead``, and tell users how to upgrade in the notes of the major version.

## Naming

A name stays for a whole major version, so check it before the release. Look at the sibling classes first, and use the same words.

- Prefix abstract classes with `Abstract`, except the test cases of PHPUnit. Suffix interfaces, traits and exceptions with `Interface`, `Trait` and `Exception`. Don't add a suffix like `Class` or `Enum`. Some old classes don't follow this. Don't rename them.
- Prefix the attributes that configure a service with `As`, like `#[AsCommand]`. Prefix the ones that fill a controller argument with `Map`, like `#[MapEntity]`.
- Use `UpperCamelCase` for enum cases, `SCREAMING_SNAKE_CASE` for constants, and `snake_case` for config options, route names, Twig variables and templates.
- Name commands and options in the imperative, `list` and not `lists`.
- When an object has one main collection, like a `CookieJar` and its cookies, use `get()`, `set()`, `has()`, `all()`, `replace()`, `remove()`, `clear()`, `isEmpty()`, `add()`, `register()`, `count()` and `keys()`. For any other collection, add the name of the thing: `getOption()`, `hasOption()`, `addOption()`. Then `all()` becomes `getOptions()`, and `replace()` becomes `setOptions()`.
- `setOption()` may add a new element. `replaceOption()` must throw when the key is unknown.

## Messages

The style tools don't check the messages of exceptions and deprecations:

- Build them with `sprintf()`. Start with a capital letter, and end with a period.
- Put double quotes around class names, options and values. Don't use backticks.
- Use `get_debug_type($value)` to show the type of a value, not `$value::class`.
- Don't change the message of an exception in a patch release, because some tools match on it.
