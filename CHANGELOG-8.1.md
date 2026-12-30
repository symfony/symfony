CHANGELOG for 8.1.x
===================

This changelog references the relevant changes (bug and security fixes) done
in 8.1 minor versions.

To get the diff for a specific change, go to https://github.com/symfony/symfony/commit/XXX where XXX is the change hash
To get the diff between two versions, go to https://github.com/symfony/symfony/compare/v8.1.0...v8.1.1

## 8.1.16 (2026-12-30)

780 changes since 8.1.15 (https://github.com/symfony/symfony/compare/v8.1.15...v8.1.16)

Contributors: aad1tyaaaaa, Abdulrhman-yaghi, abp002, AdzerKI, ahbaqdadi, alanchan-io, andreybolonin, ardazeybek-dev, AurelienPillevesse, b964r, baimocn, bardrop, bayrameker, Behruzbek007, BenRhoumaMaher, beregovoy, binaryfire, bobbyiliev, bobvandevijver, bozzolenoob, Chocapikk, clean99, clfer, codemaster844, DavidWilliamBalbino, dejagersh, dmitriybabichev, DungNguyen2203, dylanpulver, eafshary, fatihuzuntas, fatzin, ffe111, frsaghna, g-marinescu, galamshalem, gazi04, gimixjunior-coder, GrahamCampbell, hemreduru, HypeMC, Iceland26, imharjot, iskhakovzak, ismailnakkar, iwanttoescapetw, jaggx, jinwovo, jlfzzz, jomylak, jssrom, jusbenny0, kafiussamhanus, kalifg, kian0417, kjhq, Kjubikstronk, kremnyi, Lars-, lazerg, lucaszevan, lumpenop, lyrixx, maiaextenda, mansur-akhmadi, mdabydeen, Miaoutch, Mike-Animal-Counseling, mohmad-dev, Mort1d, mountaa, mydd7, nebos1, nicolas-grekas, noahboiden, Nyholm, OskarStark, ozhantr, pcbeingused33, phcorp, pouya1364, prakash, prateekbhujel, rabbybubun, ryrk1020, sadiqkhzn, savinmikhail, searchformyusername, seb-jean, semx, Sezil, skybleak333, Spomky, sylvain-duval, tamdt131005, tejas-ae, thejesh23, thunderer, tojafarov, umutdogan4291, victor-studios, Vladislavgt, wangentong50-cmyk, wfatih, wonjangcloud9, Zephyr761

## 8.1.15 (2026-12-16)

### Asset

 * bug #69272 [Asset] Fix relative asset URLs with a URL in the query string (ahbaqdadi)

### BrowserKit

 * security #cve-2026-151723 [BrowserKit] Don't let the client of HttpBrowser add its default credentials to redirects to other origins (alexandre-daubois)
 * security #cve-2026-149651 [BrowserKit][HttpClient][Webhook] Don't let UriTemplateHttpClient expand URLs that aren't templates (nicolas-grekas)

### Cache

 * security #cve-2026-149637 [Cache] Refuse Redis Cluster TLS with old phpredis (nicolas-grekas)
 * security #cve-2026-149635 [Cache] Keep TLS when connecting to the master returned by Redis Sentinel (nicolas-grekas)
 * bug #69537 [Cache] Add support for relay 0.63 (nicolas-grekas)
 * bug #69443 [Cache] Fix `ArrayAdapter` reporting a hit with null after a value fails to unserialize (nicolas-grekas)
 * bug #69295 [Cache] Reclaim expired ArrayAdapter entries before evicting live ones (kremnyi)

### Config

 * bug #69355 [Config] Reject fractional numeric strings for int-backed enums in EnumNode (prateekbhujel)

### Console

 * bug #69415 [Console] Render tables with named header cells (nicolas-grekas)
 * bug #69451 [Console] Cancel the pending alarm when the last SIGALRM handler is removed (farikd)
 * bug #69410 [Console] Preserve table cell styles on wrapped lines (kremnyi)
 * bug #69409 [Console] Keep graphemes together when wrapping output (kremnyi)
 * bug #69408 [Console] Render tables with named rows (kremnyi)
 * bug #69312 [Console] Preserve existing nodes when building a tree (ahbaqdadi)
 * bug #69283 [Console] Reject fractional and out-of-range numeric strings for int and int-backed enum inputs (prateekbhujel)
 * bug #69285 [Console] Fix resolving `InputFile` parameters from a file named `0` (nicolas-grekas)
 * bug #69282 [Console] Fix DateTimeValueResolver for epoch "0" and same-named arguments and options (prateekbhujel)
 * bug #69210 [Console] Avoid displaying inactive progress indicators when setting a message (malekkadri)

### DependencyInjection

 * bug #69396 [DependencyInjection] Fix dumped container building a shared service twice in some circular references (wilfi00)
 * bug #69284 [DependencyInjection] Reject out-of-range numbers in the `int:` env var processor (nicolas-grekas)
 * bug #69279 [DependencyInjection] Reject fractional and out-of-range numeric strings in the enum env var processor (prateekbhujel)

### DomCrawler

 * security #cve-2026-151724 [DomCrawler] Don't load XML documents that declare entities or attribute lists in their document type (mtarld)
 * bug #69488 [DomCrawler] Fix form field names that are `0` or that start with a space or a bracket (nicolas-grekas)
 * bug #69485 [DomCrawler] Fix resolving URIs against a base URI that ends with a line feed (nicolas-grekas)

### Dotenv

 * bug #69423 [Dotenv] Fix composer dump-env losing the values of HTTP_* vars (skybleak333)
 * bug #69344 [Dotenv] Fix stray brace after a default value that contains a variable (skybleak333)

### ErrorHandler

 * security #cve-2026-149630 [ErrorHandler][HttpKernel][MonologBridge] Stop exception placeholders from expanding (wachterjohannes)
 * bug #69288 [ErrorHandler] Fix rendering of trace arguments that exceed 10000 entries (binaryfire)

### ExpressionLanguage

 * security #cve-2026-149633 [ExpressionLanguage] Check the depth of the node tree while the parser builds it (nicolas-grekas)

### Filesystem

 * bug #69473 [Filesystem] Fix `Path::makeRelative()` when the roots differ only by case (nicolas-grekas)

### Finder

 * bug #69274 [Finder] Skip the UTF-8 BOM at the start of .gitignore files (bardrop)
 * bug #69236 [Finder] Honor the != operator in depth filters (ahbaqdadi)
 * bug #69211 [Finder] Reject date comparisons without a date expression (malekkadri)

### Form

 * security #cve-2026-151734 [Form] Keep the collection entries that keep_as_list renumbers submitted (mtarld)
 * security #cve-2026-149649 [Form][SecurityBundle] Reset the pending passwords of PasswordHasherListener between requests (KevinMartinsDev)
 * security #cve-2026-149616 [Form] Always validate the CSRF token, even when the size of the POST request exceeds post_max_size (mtarld)
 * bug #69420 [Form] Reject fractions in integer fields (nicolas-grekas)
 * bug #69427 [Form] Release the collected forms in FormDataCollector::reset() (ssolianyk-kodano)
 * bug #69411 [Form] Reject nonexistent local dates and times (kremnyi)
 * bug #69404 [Form] Parse percentages with negative exponents as floats (kremnyi)
 * bug #69416 [Form] Translate the timezone choices in the current locale (nicolas-grekas)
 * bug #69417 [Form] Reject NaN and infinity in number fields (nicolas-grekas)
 * bug #69407 [Form] Keep locale choices with identical display names (kremnyi)
 * bug #69403 [Form] Preserve integer amounts when applying money divisors (kremnyi)
 * bug #69402 [Form] Vary Intl choice loaders by the effective locale (kremnyi)
 * minor #69374 [Form][Validator] Review Romanian (ro) translations (Kiwi-toor)
 * minor #69229 [Form] Run the intl type tests on every ICU version (nicolas-grekas)
 * minor #69225 [Form] Fix the Arabic locale tests of IntegerTypeTest with ICU 76 and newer (kremnyi)
 * minor #69224 [Form] Fix the zero-valued date test of DateType (kremnyi)

### FrameworkBundle

 * security #cve-2026-149621 [FrameworkBundle][Routing] Keep query values from choosing redirect hosts (tucksaun)
 * bug #69503 [FrameworkBundle] Reject mailer headers without a value and accept env var lists for address headers (nicolas-grekas)
 * bug #69501 [FrameworkBundle] Accept int and float values in `translator.globals` again (nicolas-grekas)
 * bug #69426 [FrameworkBundle] Reset the default logger between requests (ssolianyk-kodano)
 * bug #69375 [FrameworkBundle][Translation] Force HTTP/1.1 for the Loco HTTP client (Florian-B)
 * bug #69251 [FrameworkBundle] Keep the methods of a retry_failed.http_codes entry given as a string (dylanpulver)
 * bug #69245 [FrameworkBundle] Clean up the state of test cases even when shutting the kernel down fails (nicolas-grekas)

### HtmlSanitizer

 * security #cve-2026-151736 [HtmlSanitizer] Don't let unclosed formatting elements exhaust the memory in NativeParser (nicolas-grekas)
 * security #cve-2026-151732 [HtmlSanitizer] Apply the URL policy to xlink:href (Kocal)
 * security #cve-2026-151731 [HtmlSanitizer] Apply the dropped and blocked elements in every context (Kocal)
 * security #cve-2026-151727 [HtmlSanitizer] Drop the SVG animations that set a link (nicolas-grekas)
 * security #cve-2026-146979 [HtmlSanitizer] Attach the fragment parsed by MastermindsParser to its document (nicolas-grekas)
 * security #cve-2026-149645 [HtmlSanitizer] Drop srcset candidates whose rebuilt URL ends with a comma (Kocal)

### HttpClient

 * security #cve-2026-149651 [HttpClient] Don't expand PSR-7 URIs as URI templates in GuzzleHttpHandler (nicolas-grekas)
 * security #cve-2026-151741 [HttpClient] Map CURLOPT_PINNEDPUBLICKEY to peer_fingerprint in GuzzleHttpHandler (nicolas-grekas)
 * security #cve-2026-151740 [HttpClient] Don't add credentials to redirects that Guzzle follows to other origins (nicolas-grekas)
 * security #cve-2026-151737 [HttpClient] Fix the Content-Length of PSR-7 request bodies that forward response streams (nicolas-grekas)
 * security #cve-2026-149626 [HttpClient] Reject hosts that transports read as another name (smnandre)
 * security #cve-2026-149625 [HttpClient] Keep decorated client options on CachingHttpClient clones (smnandre)
 * security #cve-2026-149652 [HttpClient] Fix the Content-Length of multipart bodies that forward response streams (nicolas-grekas)
 * security #cve-2026-149634 [HttpClient] Send Proxy-Authorization first and only once with NativeHttpClient (nicolas-grekas)
 * security #cve-2026-149631 [HttpClient] Don't report the user info of URLs (nicolas-grekas)
 * security #cve-2026-149624 [HttpClient] Check the pinned public key of each connection in AmpHttpClient (smnandre)
 * bug #69529 [HttpClient] Don't decode percent-encoded triplets that complete another one (smnandre)
 * bug #69316 [HttpClient] Fix CachingHttpClient reusing a response for longer than the redirects that led to it (skybleak333)
 * bug #69291 [HttpClient] Apply the trace_content option when it is set in the default options (kremnyi)
 * bug #69317 [HttpClient] Fix CachingHttpClient mixing up followed and unfollowed redirects (skybleak333)
 * bug #69315 [HttpClient] Fix CachingHttpClient letting vary fields expire before the response (skybleak333)
 * bug #69314 [HttpClient] Fix variants of a URL evicting each other from CachingHttpClient (skybleak333)
 * bug #69313 [HttpClient] Fix CachingHttpClient updating the Content-Length of a stored response from a 304 (skybleak333)
 * bug #69290 [HttpClient] Ignore negative and overflowing Retry-After delays (kremnyi)
 * bug #69275 [HttpClient] Fix leaking the curl share handle when a response outlives the request (jwage)

### HttpFoundation

 * security #cve-2026-151726 [HttpFoundation] Keep the SSL options of PostgreSQL URLs in PdoSessionHandler (nicolas-grekas)
 * security #cve-2026-151222 [HttpFoundation] Split and count the pairs of a query string like PHP in HeaderUtils::parseQuery() (nicolas-grekas)
 * security #cve-2026-149602 [HttpFoundation] Avoid trusting the proxy when Forwarded cannot be parsed (nicolas-grekas)
 * security #cve-2026-150267 [HttpFoundation] Marshall session data in MarshallingSessionHandler::updateTimestamp() (nicolas-grekas)
 * security #cve-2026-149622 [HttpFoundation] Read all the lines of trusted forwarded headers (mtarld)
 * security #cve-2026-149603 [HttpFoundation] Ignore the $_FILES entries that PHP built with only some of the file keys (nicolas-grekas)
 * security #cve-2026-149601 [HttpFoundation] Don't let a concurrent request recreate a destroyed session (nicolas-grekas)
 * bug #69531 [HttpFoundation] Match the port a request was received on in RequestMatcher (wachterjohannes)
 * bug #69533 [HttpFoundation] Ignore client IPs on the left of a hop like "unknown" or "_hidden" (nicolas-grekas)
 * bug #69528 [HttpFoundation] Use the decoded query in the URI of requests built by Request::create() (wachterjohannes)
 * bug #69388 [HttpFoundation] Reject empty HTTP method overrides (nicolas-grekas)
 * bug #69352 [HttpFoundation] Reject non-integer numeric values in ParameterBag::getEnum() (prateekbhujel)
 * bug #69298 [HttpFoundation] Prevent precision loss when changing JSON encoding options (kremnyi)
 * bug #69297 [HttpFoundation] Fix `StreamedJsonResponse` when the data holds references or the placeholder text (kremnyi)
 * bug #69296 [HttpFoundation] Honor JSON_FORCE_OBJECT for streamed iterables (kremnyi)
 * bug #69292 [HttpFoundation] Fix unsatisfiable ranges in BinaryFileResponse (kremnyi)
 * bug #69214 [HttpFoundation] Clear pending messages in AutoExpireFlashBag (malekkadri)

### HttpKernel

 * security #cve-2026-150097 [HttpKernel] Evaluate #[Cache] once all the attributes of the controller have been handled (wachterjohannes)
 * security #cve-2026-149628 [HttpKernel] Reject URIs that parse_url() rewrites (wachterjohannes)
 * security #cve-2026-149636 [HttpKernel][Serializer] Stop denormalizing lists once enough errors are collected (wachterjohannes)
 * security #cve-2026-149646 [HttpKernel] Use a collision resistant hash for the content digest of the HttpCache store (wachterjohannes)
 * security #cve-2026-149623 [HttpKernel] Send only the validators of the cache entry when HttpCache revalidates it (wachterjohannes)
 * security #cve-2026-149618 [HttpKernel] Don't apply the default TTL of HttpCache to responses marked private (wachterjohannes)
 * security #cve-2026-149617 [HttpKernel] Skip comments and CDATA sections when processing ESI tags, and limit the depth of nested includes (wachterjohannes)
 * bug #69530 [HttpKernel] Apply `#[RateLimit]` on kernels without `ControllerAttributesListener` (nicolas-grekas)
 * bug #69456 [HttpKernel] Reset CSP nonces in DumpDataCollector::reset() (prateekbhujel)
 * bug #69455 [HttpKernel] Reset cached state in LoggerDataCollector and EventDataCollector (prateekbhujel)
 * bug #69351 [HttpKernel] Reject fractional and out-of-range numeric values for int parameters in RequestAttributeValueResolver (prateekbhujel)
 * bug #69354 [HttpKernel] Handle TypeError and fractional numeric strings for BackedEnum in QueryParameterValueResolver (prateekbhujel)
 * bug #69280 [HttpKernel] Reject non-integer numeric strings for int-backed enums in BackedEnumValueResolver (prateekbhujel)
 * bug #69281 [HttpKernel] Handle Unix epoch "0" in DateTimeValueResolver (prateekbhujel)

### Intl

 * bug #69306 [Intl] Fix a deprecation in Timezones::getGmtOffset() for offsets with seconds (kremnyi)

### JsonPath

 * security #cve-2026-151730 [JsonPath] Bound the work of unions and filters in find() (alexandre-daubois)
 * security #cve-2026-151729 [JsonPath] Don't copy the arrays and objects of the document again for each node (alexandre-daubois)
 * bug #69457 [JsonPath] Validate escape sequences and surrogate pairs during tokenization (prateekbhujel)
 * bug #69329 [JsonPath] Fix relative queries with several brackets or whitespace in filters (skybleak333)
 * bug #69332 [JsonPath] Fix reading streams when a value is not of the type a selector expects (skybleak333)
 * bug #69330 [JsonPath] Fix valid filters being rejected and invalid operands being accepted (skybleak333)
 * bug #69331 [JsonPath] Fix nested filters combining several conditions (skybleak333)
 * bug #69299 [JsonPath] Reject trailing whitespace in queries (kremnyi)

### Mailer

 * security #cve-2026-151733 [Mailer] Reject S/MIME encryption of a blind copy shared with other recipients (Kocal)
 * security #cve-2026-149610 [Mailer] End the lines of SMTP data with CRLF and double their leading dot (Kocal)
 * bug #69525 [Mailer] Encode the sender in the URL of MicrosoftGraphApiTransport (Kocal)
 * bug #69449 [Mailer][Resend] Fix sending tags, folded headers, `Sender` and `Return-Path` (nicolas-grekas)
 * bug #69441 [Mailer][Infobip] Match `X-Infobip-*` header names case-insensitively (nicolas-grekas)
 * bug #69437 [Mailer] Do not send the Reply-To header twice in ResendApiTransport (prakash)
 * bug #69429 [Mailer] Fix collecting messages after `MessageLoggerListener` is reset (nicolas-grekas)
 * bug #69359 [Mailer][Mime] Throw exception when domain cannot be converted to ASCII (tunterreitmeier)

### Messenger

 * security #cve-2026-149653 [Messenger] Keep TLS for Redis Sentinel master connections (nicolas-grekas)
 * security #cve-2026-149654 [Messenger] Keep TLS when connecting to Redis Cluster nodes (nicolas-grekas)
 * bug #69310 [Messenger] Poll the receivers right away when a PostgreSQL NOTIFY wakes the worker up (mattleads)
 * bug #69269 [Messenger] Fix serialization of invalid UTF-8 exception messages (dalerazimov)
 * bug #69252 [Messenger] Deduplicate messages that reuse a `DeduplicateStamp` instance (nicolas-grekas)

### Mime

 * security #cve-2026-149608 [Mime] Sign the headers of the body part in DKIM signatures (Kocal)
 * security #cve-2026-149607 [Mime] Keep an addr-spec that holds angle brackets whole in Address::create() (Kocal)
 * security #cve-2026-149606 [Mime] Merge encoded words without splicing the token list (Kocal)
 * security #cve-2026-149605 [Mime] Check display names against an unambiguous phrase pattern (Kocal)
 * security #cve-2026-149604 [Mime] Don't read the rest of the data again after an invalid UTF-8 sequence (Kocal)
 * bug #69534 [Mime] Reject specials outside of quoted strings, comments and domain-literals in Address (Kocal)
 * bug #69345 [Mime] Encode backslashes in the names of addresses with non-ASCII characters (skybleak333)
 * bug #69301 [Mime] Fix Address::create() with a quoted display name (kremnyi)

### MonologBridge

 * bug #69361 [MonologBridge] Keep the quotes of context values replaced in ConsoleFormatter (wfatih)

### Notifier

 * security #cve-2026-151735 [Notifier][Smsense] Encode the sender, the text and the phone number in the request URL (Kocal)
 * bug #69526 [Notifier] Encode the account id in the URL of BandwidthTransport (Kocal)
 * bug #69524 [Notifier] Encode the recipient id in the URL of the Discord bot and Matrix transports (Kocal)
 * bug #69343 [Notifier][Ntfy] Pass HTTP client and dispatcher to transport (Roman3349)
 * bug #69242 [Notifier] Fix Transport::fromDsn() with failover and round-robin DSNs (nicolas-grekas)

### ObjectMapper

 * bug #69515 [ObjectMapper] Fix source getters being ignored when a class-level transform creates the target (HypeMC)
 * bug #69510 [ObjectMapper] Fix the constructor being skipped when a class-level transform returns the target as is (HypeMC)
 * bug #69516 [ObjectMapper] Fix static properties being read and written as instance properties without a property accessor (HypeMC)
 * bug #69433 [ObjectMapper] Fix the target's constructor resetting the values merged from a nested object (HypeMC)
 * bug #69432 [ObjectMapper] Fix promoted properties not being mapped when a class-level transform creates the target (HypeMC)
 * bug #69333 [ObjectMapper] Fix the reverse class map applying a target `#[Map]` without `source` when the source declares the mapping (HypeMC)
 * bug #69369 [ObjectMapper] Fix lazy ghosts replacing already mapped objects and preventing nested merges (nicolas-grekas)
 * bug #69368 [ObjectMapper] Fix a self-reference reusing the target when the property maps to another class (kian0417)
 * bug #69308 [ObjectMapper] Fix the reverse class map applying the outgoing `#[Map]` of a target property (HypeMC)
 * bug #69307 [ObjectMapper] Fix closures throwing when used as conditions or transforms (HypeMC)
 * bug #69334 [ObjectMapper] Fix applying a target's `#[Map]` meant for other mappings when the source has none (HypeMC)
 * bug #69318 [ObjectMapper] Fix objects that are referenced several times being mapped several times (skybleak333)

### Process

 * bug #69504 [Process] Throw a LogicException when proc_get_status() or proc_close() is disabled (nicolas-grekas)
 * bug #69498 [Process] Fix busy loop when an InputStream onEmpty callback returns an empty iterator (nicolas-grekas)
 * bug #69287 [Process] Always restore the error handler in UnixPipes::readAndWrite() (binaryfire)

### PropertyAccess

 * bug #69517 [PropertyAccess] Fix reading and writing public static properties as instance properties (HypeMC)
 * bug #69506 [PropertyAccess][PropertyInfo] Fix writing uninitialized public(set) readonly properties (nicolas-grekas)

### PsrHttpMessageBridge

 * security #cve-2026-149648 [PsrHttpMessageBridge] Ignore the header names that contain underscores (mtarld)
 * security #cve-2026-149647 [PsrHttpMessageBridge] Keep the query string in sync with the query params (mtarld)
 * bug #69360 [PsrHttpMessageBridge] Keep the protocol version when converting requests (wfatih)

### Routing

 * security #cve-2026-149620 [Routing] Inline the locale of localized routes spelled "{!_locale}" (tucksaun)
 * security #cve-2026-149619 [Routing] Don't let the first variable of an all-optional path be empty (tucksaun)
 * bug #69532 [Routing] Reject _controller and _firewall_context as route parameters (nicolas-grekas)
 * bug #69389 [Routing] Skip the FQCN alias when the `__invoke()` route is excluded by `env` (nicolas-grekas)

### Security

 * security #cve-2026-151739 [Security] Check `#[IsCsrfTokenValid]` on kernels without `ControllerAttributesListener` (nicolas-grekas)
 * security #cve-2026-149632 [Security][SecurityBundle] Bind remember-me tokens to the authenticating provider (nicolas-grekas)
 * security #cve-2026-149629 [Security] Replace saved session IDs after login and remember-me (wachterjohannes)
 * security #cve-2026-151728 [Security] Start the session before invalidating it on logout (nicolas-grekas)
 * security #cve-2026-149627 [Security] Don't consider impersonations started from a remember-me token as fully authenticated (nicolas-grekas)
 * security #cve-2026-149612 [Security][SecurityBundle] Sign login links with a key of their own (welcoMattic)

### SecurityBundle

 * security #cve-2026-149650 [SecurityBundle] Migrate the session when Security::login() logs in on another firewall (wachterjohannes)

### Semaphore

 * bug #69234 [Semaphore] Release locks from incomplete acquisitions (skybleak333)

### Serializer

 * security #cve-2026-151725 [Serializer] Limit how many times the types of nested unions denormalize the same values (nicolas-grekas)
 * security #cve-2026-149611 [Serializer] Reject XML document types and malformed declarations before parsing (smnandre)
 * security #cve-2026-149636 [Serializer] Stop denormalizing lists once enough errors are collected (nicolas-grekas)
 * security #cve-2026-149615 [Serializer] Copy the attribute metadata that a class takes from its parent or interfaces (mtarld)
 * security #cve-2026-149614 [Serializer] Don't denormalize constructor arguments twice when collecting errors (mtarld)
 * security #cve-2026-149613 [Serializer] Don't build file objects from data in object normalizers (mtarld)
 * security #cve-2026-149609 [Serializer] Handle collisions between flat and nested CSV headers (smnandre)
 * bug #69483 [Serializer] Keep columns added after the first row of headerless CSV (kremnyi)
 * bug #69353 [Serializer] Reject fractional numeric strings for int-backed enums in BackedEnumNormalizer (prateekbhujel)
 * bug #69293 [Serializer] Fix negative fractional Unix timestamps in DateTimeNormalizer (kremnyi)
 * bug #69348 [Serializer] Fix XmlEncoder losing carriage returns in CDATA sections (skybleak333)
 * bug #69294 [Serializer] Reject CSV columns that collide when flattened (kremnyi)
 * bug #69289 [Serializer] Reject conflicting nested CSV headers (kremnyi)

### String

 * bug #69487 [String] Fix the misspelled "indicies" plural of "index" (eafshary)
 * bug #69419 [String] Fix camel() and snake() of the words after the first one in unicode strings (skybleak333)

### Translation

 * bug #69450 [Translation] Preserve literal values when dumping INI translations (ahbaqdadi)
 * bug #69405 [Translation] Resolve translatable global parameters independently of their registration order (kremnyi)
 * bug #69406 [Translation] Refresh dependent translations when resources change (kremnyi)
 * bug #69381 [Translation][Validator] Add the missing plural forms of translated messages (nicolas-grekas)
 * bug #69305 [Translation] Don't unescape the messages of MO files (kremnyi)

### Tui

 * security #cve-2026-151803 [Tui] Strip the control characters that entities decode to in MarkdownWidget (nicolas-grekas)
 * bug #69494 [Tui] Stop merging kills across cursor moves in the editor (nicolas-grekas)
 * bug #69413 [Tui] Keep the messages of loaders and progress bars on one row (nicolas-grekas)
 * bug #69400 [Tui] Keep UTF-8 characters and pastes split across reads intact (nicolas-grekas)
 * bug #69399 [Tui] Read the F1 to F5 keys of the Linux console (nicolas-grekas)
 * bug #69391 [Tui] Wrap the description of a setting instead of cutting it (phcorp)
 * bug #69397 [Tui] Keep words and wide characters whole in Markdown tables (phcorp)
 * bug #69395 [Tui] Match Alt+Shift+letter without the Kitty protocol (phcorp)
 * bug #69398 [Tui] Don't type a split escape sequence as text (phcorp)
 * bug #69394 [Tui] Keep labels with line breaks on their row in select and settings lists (phcorp)
 * bug #69390 [Tui] Move through the rows of wrapped lines in the editor (phcorp)
 * bug #69392 [Tui] Show empty list items in Markdown (phcorp)
 * bug #69385 [Tui] Move the cursor below the frame on stop when a repaint is pending (nicolas-grekas)
 * bug #69376 [Tui] Match key bindings that use a double quote (nicolas-grekas)
 * bug #69379 [Tui] Don't draw after the Tui is stopped (phcorp)
 * bug #69386 [Tui] Yank the pasted content of a killed paste marker (nicolas-grekas)
 * bug #69383 [Tui] Resume widget animations when a stopped Tui starts again (nicolas-grekas)
 * bug #69378 [Tui] Redraw the screen when a stopped Tui starts again (phcorp)
 * bug #69380 [Tui] Keep paste markers whole when editing around them (phcorp)
 * bug #69370 [Tui] Match key bindings that name a shifted symbol (phcorp)
 * bug #69372 [Tui] Don't leak key releases to the shell on exit (phcorp)
 * bug #69371 [Tui] Match Latin key bindings on non-Latin keyboard layouts (phcorp)
 * bug #69373 [Tui] Name the configured keys in the hint of SettingsListWidget (phcorp)
 * bug #69367 [Tui] Keep the color of multi-line tokens in Markdown code blocks (nicolas-grekas)
 * bug #69357 [Tui] Wrap long code lines in Markdown instead of cutting them (phcorp)
 * bug #69337 [Tui] Don't repeat the URL of a Markdown autolink (phcorp)
 * bug #69336 [Tui] Read every key sent in xterm's modifyOtherKeys format (phcorp)
 * bug #69335 [Tui] Forget the last kill and yank when the text of an editor is replaced (phcorp)
 * bug #69243 [Tui] Fix loading non-ASCII characters from FIGlet fonts (nicolas-grekas)
 * bug #69231 [Tui] Remove newlines from values given to InputWidget::setValue() (nicolas-grekas)

### Validator

 * security #cve-2026-151738 [Validator] Don't parse XML documents that declare entities or attribute lists in their document type in XmlValidator (mtarld)
 * bug #69536 [Validator] Fix typos in Turkish translations (nicolas-grekas)
 * minor #69513 [Validator] Fix Turkish messages for inclusive comparisons (ozhantr)

### VarExporter

 * bug #69304 [VarExporter] Fix exporting a root object that needs its children in __unserialize() (kremnyi)
 * bug #69347 [VarExporter] Fix exporting the key 0 after a negative key (skybleak333)

### WebLink

 * bug #69302 [WebLink] Fix unescaping of quoted values in HttpHeaderParser (kremnyi)
 * minor #69538 [WebLink] Make the linear-time tests robust to timing noise (nicolas-grekas)

### WebProfilerBundle

 * bug #69508 [WebProfilerBundle] Load the toolbar a Turbo morph leaves in the page (arturbordignon)
 * bug #69505 [WebProfilerBundle] Parse Content-Security-Policy headers like browsers do (wfatih)
 * minor #69540 [WebProfilerBundle] Make MinifyTest check toolbar_js.html.twig too (nicolas-grekas)

### Yaml

 * bug #69543 [Yaml] Fix ignoring characters after the closing quote of `!!str` and `!!binary` scalars (nicolas-grekas)
 * bug #69542 [Yaml] Fix parsing flow mapping values that start with a colon (nicolas-grekas)
 * bug #69522 [Yaml] Parse single pair mappings with a quoted key in flow sequences (dmitriybabichev)
 * bug #69346 [Yaml] Fix parsing unquoted multi-line scalars containing an empty line (mjmconvento)
 * bug #69300 [Yaml] Keep the tag of a top-level value written on the next line (kremnyi)

### Other

 * bug #69452 Fix lossy conversions to and from bool (nicolas-grekas)
 * minor #69484 Add rules on resource use to the review skill (nicolas-grekas)

## 8.1.14 (2026-12-10)

### AssetMapper

 * bug #69197 [AssetMapper] Fix JavaScript imports resolved to the wrong asset when a dependency has circular imports (nicolas-grekas)
 * bug #68556 [AssetMapper] Download the files referenced by every extra file of a package (cestercian)
 * bug #68527 [AssetMapper] Fix `importmap:audit` crashing on error responses that contain `%` (nicolas-grekas)
 * minor #68518 [AssetMapper] Move the files written by tests out of the source tree (clfer)

### BrowserKit

 * bug #68784 [BrowserKit] Strip the userinfo and the fragment from the Referer header (alexandre-daubois)

### Cache

 * bug #69202 [Cache][Messenger] Reject Redis host keys that have an invalid port (nicolas-grekas)
 * bug #68811 [Cache][Messenger] Reject Redis DSNs that list hosts without keys (nicolas-grekas)
 * bug #68612 [Cache] Keep live sub-namespaces connected when clearing an ArrayAdapter (shuvroroy)
 * bug #68598 [Cache] Fix integer overflow in PdoAdapter and DoctrineDbalAdapter when items expire after 2038 (nicolas-grekas)
 * minor #68517 [Cache] Fix the timing-sensitive Couchbase expiration tests (clfer)

### CI

 * minor #69149 [CI] Ignore the line of anonymous classes when comparing PHPStan errors (OskarStark)
 * minor #69163 [CI] Fix PHPStan not running on 7.4 and fail when it writes no report (nicolas-grekas)

### Config

 * bug #69191 [Config] Don't restrict the keys of prototyped arrays to strings in generated array shapes (nicolas-grekas)
 * bug #69153 [Config] Fix integer and float nodes with defaultNull() rejecting an explicit null (dylanpulver)
 * bug #69164 [Config] Fix string nodes with defaultNull() turning an explicit null into an empty string (nicolas-grekas)
 * bug #69089 [Config] Fix DirectoryResource::isFresh() when a subdirectory is unreadable (nicolas-grekas)
 * bug #68877 [Config] Fix a TypeError when a non-string scalar is given under a singular key (nicolas-grekas)
 * bug #68825 [Config][FrameworkBundle] Fix array nodes with `defaultNull()` rejecting an explicit null (nicolas-grekas)
 * bug #68701 [Config] Speed up the freshness check of glob resources (nicolas-grekas)
 * bug #68700 [Config] Check a `GlobResource` once per process when several caches hold it (abp002)

### Console

 * bug #69201 [Console] Keep UTF-8 answers piped into stdin on Windows (nicolas-grekas)
 * bug #69185 [Console] Resolve `#[MapInput]` values with the value resolvers before interaction (nicolas-grekas)
 * bug #69171 [Console] Fix `#[Ask]` and `#[Interact]` when the command code is a static closure or a function (nicolas-grekas)
 * bug #69168 [Console] Fix profiling a command whose code is a function or a static closure (nicolas-grekas)
 * bug #69162 [Console] Avoid autoloading while Windows OEM codepage is active (pcbeingused33)
 * bug #69087 [Console][FrameworkBundle] Escape text in XML descriptors (nicolas-grekas)
 * bug #69069 [Console] Fix completing arguments after an invalid `--option=` (nicolas-grekas)
 * bug #68870 [Console] Reject invalid backed enum values of #[MapInput] DTOs before interaction (pcbeingused33)
 * bug #68861 [Console] Preserve UTF-8 answers from non-stdin streams on Windows (malekkadri)
 * bug #68809 [Console] Resolve UID and InputFile properties of #[MapInput] DTOs (pcbeingused33)
 * bug #68834 [Console] Fix `#[AutowireInline]` on command arguments (nicolas-grekas)
 * bug #68821 [Console] Reject hex colors with invalid digits (nicolas-grekas)
 * bug #68735 [Console] Fix wrapping text with CRLF line breaks (nicolas-grekas)
 * bug #68749 [Console] Fix the width of table columns whose style has another cell content format (nicolas-grekas)
 * bug #68745 [Console] Fix the prompt of a multiselect question whose default is given as values (nicolas-grekas)
 * bug #68738 [Console] Don't drop output written to a non-blocking stream (nicolas-grekas)
 * bug #68727 [Console] Preserve text when wrapping with a custom line break (ahbaqdadi)
 * bug #68605 [Console] Keep styled output spacing in sync with verbosity changes (Boulea7)
 * bug #68566 [Console] Allow selecting false values in ChoiceQuestion (malekkadri)
 * bug #68545 [Console] Fix disabling value resolvers in debug mode (nicolas-grekas)

### CssSelector

 * bug #69188 [CssSelector] Fix two edge cases with comments (nicolas-grekas)
 * bug #69144 [CssSelector] Fix "0" attribute values, `~=` with whitespace and escape decoding (nicolas-grekas)
 * bug #69065 [CssSelector] Limit selectors to 512 simple selectors and combinators (nicolas-grekas)
 * bug #69045 [CssSelector] Fix `*-of-type` pseudo-classes without a type after `:has()` (nicolas-grekas)
 * bug #69044 [CssSelector] Translate long chains of combinators inside `:is()` and `:where()` in linear time (nicolas-grekas)
 * bug #69039 [CssSelector] Translate long chains of `:not()` in linear time (nicolas-grekas)
 * bug #69040 [CssSelector] Fix quadratic token probing in Reader::findPattern() (nicolas-grekas)
 * bug #69020 [CssSelector] Fix attribute suffix matching for multibyte characters (ahbaqdadi)
 * bug #69027 [CssSelector] Translate long chains of conditions and combinators in linear time (nicolas-grekas)
 * bug #69008 [CssSelector] Fix cubic time when parsing chains of pseudo-classes (nicolas-grekas)
 * bug #68826 [CssSelector] Fix `:is()` and `:where()` edge cases, and `*-of-type` pseudo-classes without a type (nicolas-grekas)
 * bug #68827 [CssSelector] Fix structural pseudo-classes after the `+` and `~` combinators of `:has()` (nicolas-grekas)
 * minor #69096 [CssSelector] Widen the time limit of the long-chain translation test (nicolas-grekas)

### DependencyInjection

 * bug #69134 [DependencyInjection][Dotenv] Don't read request headers for HTTP_* env vars when Dotenv didn't run (nicolas-grekas)
 * bug #69093 [DependencyInjection] Fix PhpDumper exporting multiline and concatenated env values (prateekbhujel)
 * bug #69047 [DependencyInjection][Dotenv] Don't read HTTP_* env vars from request headers (nicolas-grekas)
 * bug #68837 [DependencyInjection] Test that `AbstractKernel` rejects a `Stringable` environment when unserializing (nicolas-grekas)
 * bug #68818 [DependencyInjection] Throw a clear error for `#[Autowire(lazy: true)]` on untyped arguments (nicolas-grekas)
 * bug #68638 [DependencyInjection] Match Graphviz aliases by exact service ID (Tong-bit-art)

### DoctrineBridge

 * bug #69200 [DoctrineBridge] Ignore identifiers that contain arrays in EntityValueResolver (nicolas-grekas)
 * bug #69073 [DoctrineBridge] Fix the inputs read by the console `EntityValueResolver` (nicolas-grekas)
 * bug #69068 [DoctrineBridge] Honor disabled MapEntity attributes in console commands (malekkadri)
 * bug #68704 [DoctrineBridge] Reject UID objects the column type cannot read back (cestercian)
 * bug #68599 [DoctrineBridge] Fix AbstractUidType subclasses without getName() on DBAL 4 (DominicLuidold)
 * bug #68590 [DoctrineBridge][HttpKernel][Mime][Security] Fix the session Expires header and date tests during the repeated hour of a DST change (clfer)
 * bug #68536 [DoctrineBridge] Leave standalone tables out when SchemaTool creates or drops some entities only (nicolas-grekas)

### DomCrawler

 * bug #69084 [DomCrawler] Fix misleading errors on undefined namespace prefixes (nicolas-grekas)
 * bug #68981 [DomCrawler] Look up the namespaces of many context nodes in linear time (nicolas-grekas)
 * bug #68980 [DomCrawler] Don't collect every in-scope namespace when matching selectors and reading forms (nicolas-grekas)
 * bug #68971 [DomCrawler] Fix selector matching and form fields for nodes outside the main document tree (nicolas-grekas)
 * bug #68961 [DomCrawler] Don't collect every in-scope namespace on each XPath query (nicolas-grekas)
 * bug #68960 [DomCrawler] Speed up duplicate node checks for large selections (andreybolonin, nicolas-grekas)
 * bug #68930 [DomCrawler] Look up namespace prefixes in linear time (nicolas-grekas)
 * bug #68613 [DomCrawler] Preserve fragments when building GET form URIs (shuvroroy)

### Dotenv

 * bug #69123 [Dotenv] Fix line numbers in errors that follow a multi-line quoted value (nicolas-grekas)
 * bug #69122 [Dotenv] Fix infinite loop when a .env file ends with an unclosed `$(` (nicolas-grekas)
 * bug #69086 [Dotenv] Don't read request headers for HTTP_* vars listed in SYMFONY_DOTENV_VARS (nicolas-grekas)
 * bug #69063 [Dotenv] Don't expose HTTP_* env vars as request headers (nicolas-grekas)

### ErrorHandler

 * bug #69142 [ErrorHandler] Fix rendering HTTP exceptions that have array header values (nicolas-grekas)
 * bug #68988 [ErrorHandler] Keep "Vary: Accept" on serialized error pages when the exception sets a Vary header (Neirda24)

### ExpressionLanguage

 * bug #69158 [ExpressionLanguage] Fix compiling null-safe array access inside null coalescing (prateekbhujel)
 * bug #69157 [ExpressionLanguage] Don't short-circuit method calls or coalesce array keys under ?? (prateekbhujel)
 * bug #69079 [ExpressionLanguage] Throw when PCRE fails in the "matches" operator instead of reporting no match (nicolas-grekas)
 * bug #68635 [ExpressionLanguage] Preserve whitespace in quoted strings (malekkadri)

### Filesystem

 * bug #68553 [Filesystem] Check all roots when finding the common base path (ahbaqdadi)

### Finder

 * bug #69148 [Finder] Fix gitignore bracket expressions and repositories at the root of a filesystem (nicolas-grekas)
 * bug #68699 [Finder] Fix consecutive asterisks matching slashes in .gitignore patterns (Asimmirzac)

### Form

 * bug #69206 [Form][Validator] Fix handling of years below 101 and outside the Unix timestamp range (malekkadri, nicolas-grekas)
 * bug #69199 [Form] Map violations to child forms in linear time (nicolas-grekas)
 * bug #69190 [Form] Reject datetime-local values with trailing data (nicolas-grekas)
 * bug #69172 [Form] Fix the CSRF token of a root `CollectionType` being rendered as an entry (nicolas-grekas)
 * bug #69011 [Form] Stop the validity check at the first error (andreybolonin, nicolas-grekas)
 * bug #69028 [Form] Fix how `CachingFactoryDecorator` computes its cache keys (nicolas-grekas)
 * bug #68702 [Form][SecurityBundle] Reset the pending passwords of PasswordHasherListener between requests (KevinMartinsDev)
 * bug #68848 [Form] Fix ChoiceType reporting the unknown values of another form built from the same config (nicolas-grekas)
 * bug #68816 [Form] Honor the count unit and charset of `Length` constraints in `ValidatorTypeGuesser` (nicolas-grekas)
 * bug #68823 [Form] Fix duplicate errors for failed uploads validated by a `File` constraint (nicolas-grekas)
 * bug #68822 [Form] Fix where `collection_entry` is inserted in the block prefixes of entries added on submit (nicolas-grekas)
 * bug #68733 [Form] Support empty_data closures in compound DateIntervalType fields (nicolas-grekas)
 * bug #68633 [Form] Support empty_data closures in compound WeekType fields (ahbaqdadi)
 * bug #68588 [Form] Format weeks in single-text date interval fields (ahbaqdadi)
 * minor #68562 [Form][Validator] Review Brazilian Portuguese (pt_BR) translations (andretorresdg)
 * minor #68554 [Form][Security][Validator] Add Korean (ko) translations (wonjangcloud9)
 * minor #68496 [Form][Validator] Review Armenian (hy) translations (dbuhonov)

### FrameworkBundle

 * bug #69194 [FrameworkBundle][SecurityBundle] Don't turn dashes into underscores in configured names (nicolas-grekas)
 * bug #69176 [FrameworkBundle] Don't report missing messages as fallback in debug:translation (nicolas-grekas)
 * bug #69181 [FrameworkBundle] Don't keep the route collection when resolving its parameters fails (nicolas-grekas)
 * bug #69180 [FrameworkBundle] Fix validation.auto_mapping turning a null namespace value into an empty namespace (nicolas-grekas)
 * bug #69159 [FrameworkBundle] Scope ConsoleProfilerListener state per command (prateekbhujel)
 * bug #69155 [FrameworkBundle][HttpKernel] Give uploaded files to `#[MapRequestPayload]` only for properties typed for files (nicolas-grekas)
 * bug #69075 [FrameworkBundle] Reset the test session listener on kernel shutdown (neothone)
 * bug #69090 [FrameworkBundle] Rebuild the caches when services.yaml or routes.yaml is created (nicolas-grekas)
 * bug #69091 [FrameworkBundle] Escape percent signs in the `.kernel.config_dir` parameter (nicolas-grekas)
 * bug #69049 [FrameworkBundle][SecurityBundle] Don't reuse the port of a previous request in scheme redirects (nicolas-grekas)
 * bug #68976 [FrameworkBundle] Fix failure transports configured by service id (nicolas-grekas)
 * bug #68895 [FrameworkBundle][Routing] Reject a host or path parameter that would override the target of a redirection (tucksaun, nicolas-grekas)
 * bug #68927 [FrameworkBundle] Disable HTTP/2 push on the default HTTP client (Amoifr)
 * bug #68833 [FrameworkBundle] Fix the name of the `symfony/web-link` package (nicolas-grekas)
 * bug #68824 [FrameworkBundle] Fix `debug:config --resolve-env` and `debug:container --parameter` showing `%%` instead of `%` (nicolas-grekas)
 * bug #68813 [FrameworkBundle] Keep the transports of the notifier channels when their message bus is disabled (nicolas-grekas)
 * bug #68754 [FrameworkBundle] List the inner bundle class in kernel.bundles for MicroKernelTrait (lazerg)
 * bug #68742 [FrameworkBundle] Fix `retry_failed.http_codes` and `validation.auto_mapping` rejecting their documented shapes (nicolas-grekas)
 * minor #68748 [FrameworkBundle][Translation] Fix tests losing their temp dir to a parallel tempnam() on Windows (clfer)
 * minor #68552 [FrameworkBundle] Accept any type for the locale of routes in the reference fixture (nicolas-grekas)

### HtmlSanitizer

 * bug #68998 [HtmlSanitizer] Fix `sanitizeFor()` when the input contains a `<frameset>` tag (nicolas-grekas)
 * bug #68997 [HtmlSanitizer] Render deeply nested elements in linear time (nicolas-grekas)
 * bug #68959 [HtmlSanitizer] Attach the fragment parsed by MastermindsParser to its document (nicolas-grekas)
 * bug #68906 [HtmlSanitizer] Attach the context element of table-related contexts to its document (Kocal)
 * bug #68903 [HtmlSanitizer] Don't allow data URLs in embedded documents when media hosts are restricted (Kocal)
 * bug #68772 [HtmlSanitizer] Turn the named targets of forms into _blank and drop their opener link type (Kocal)
 * bug #68660 [HtmlSanitizer] Keep the name attribute of map elements in the safe config (whoalin1)

### HttpClient

 * bug #69150 [HttpClient] Fix the query given to withOptions() and headers that have several values (nicolas-grekas)
 * bug #69136 [HttpClient] Don't scan the pending event again for each chunk in EventSourceHttpClient (nicolas-grekas)
 * bug #69101 [HttpClient] Don't let unused pushed responses break later requests of AmpHttpClient (nicolas-grekas)
 * bug #69130 [HttpClient] Don't create one cache item per chunk of the body in CachingHttpClient (nicolas-grekas)
 * bug #69104 [HttpClient] Parse server-sent events in linear time (nicolas-grekas)
 * bug #69102 [HttpClient] Parse the response headers only on the first and last chunks in CachingHttpClient (nicolas-grekas)
 * bug #69099 [HttpClient] Generate a random boundary for each multipart body (nicolas-grekas)
 * bug #69114 [HttpClient] Read the queued activity of responses in linear time (nicolas-grekas)
 * bug #69103 [HttpClient] Remove dot-segments from URL paths in linear time (nicolas-grekas)
 * bug #69097 [HttpClient] Let the client decorated by NoPrivateNetworkHttpClient apply its default max_redirects option (nicolas-grekas)
 * bug #69098 [HttpClient] Don't send Basic credentials when Guzzle asks for another auth type in GuzzleHttpHandler (nicolas-grekas)
 * bug #69100 [HttpClient] Check the credentials of pushed responses against their promised request in AmpHttpClient (nicolas-grekas)
 * bug #69062 [HttpClient] Don't let decorated clients add back the credentials and headers that a request removes (nicolas-grekas)
 * bug #68985 [HttpClient] Make withOptions() win over the options of a scope in ScopingHttpClient (smnandre)
 * bug #68989 [HttpClient] Don't report the user info of URLs (nicolas-grekas)
 * bug #68984 [HttpClient] Do not expose credentials in exception messages (nicolas-grekas)
 * bug #68987 [HttpClient] Fail a response that times out before the end of its headers with NativeHttpClient (nicolas-grekas)
 * bug #68931 [HttpClient] Don't fail requests that receive a push when AmpHttpClient accepts none (nicolas-grekas)
 * bug #68929 [HttpClient] Reject pushed responses for requests that use other TLS options (nicolas-grekas)
 * bug #68866 [HttpClient] Fail a response whose connection closes before the end of its headers with NativeHttpClient (nicolas-grekas)
 * bug #68863 [HttpClient] Fail a response whose connection closes before the end of its headers with CurlHttpClient (jwage)
 * bug #68775 [HttpClient] Add the headers of PSR-7 responses with one call per name (Spomky, nicolas-grekas)
 * bug #68789 [HttpClient] Reject pushed responses of another origin in AmpHttpClient (smnandre)
 * bug #68557 [HttpClient] Fix replaying HAR responses with retries and max_duration (guillaumedelre)
 * bug #68529 [HttpClient] Do not expose credentials in exception messages (nicolas-grekas)
 * bug #68493 [HttpClient] Fix CPU usage of AmpHttpClient with many concurrent streams (jwage)
 * minor #69119 [HttpClient] Fix CS and a missing dns-sensitive group (nicolas-grekas)
 * minor #68677 [HttpClient] Mark AmpHttpClientTest::testSeekAsyncStream() as transient on Windows (clfer)
 * minor #68514 [HttpClient] Use a slower endpoint in the timeout-on-initialize/destruct tests (clfer)

### HttpFoundation

 * bug #69146 [HttpFoundation] Fix case-sensitive matching of MIME types and `Prefer` values (nicolas-grekas)
 * bug #69145 [HttpFoundation] Fix `Request::getPreferredLanguage()` and `getLanguages()` with arrays that are not lists (nicolas-grekas)
 * bug #69005 [HttpFoundation] Generate the fallback filename of BinaryFileResponse in linear time (wachterjohannes)
 * bug #69004 [HttpFoundation] Throw when PCRE fails to match a request instead of reporting no match (wachterjohannes)
 * bug #68996 [HttpFoundation] Read the scheme of the URI case-insensitively in Request::create() (nicolas-grekas)
 * bug #68995 [HttpFoundation] Reject http and https URIs without a host in Request::create() (wachterjohannes)
 * bug #68958 [HttpFoundation] Ignore the values an Accept header marks as unacceptable with q=0 (Neirda24, nicolas-grekas)
 * bug #68925 [HttpFoundation] Ignore a trusted `X-Forwarded-Prefix` that isn't a path (nicolas-grekas)
 * bug #68764 [HttpFoundation] Don't let "$" match before a trailing newline in request matchers (yceruto)
 * bug #68770 [HttpFoundation] Don't build a base URL that starts with a host after tabs or newlines (nicolas-grekas)
 * bug #68637 [HttpFoundation] Preserve ampersands in query values with custom separators (malekkadri)
 * bug #68736 [HttpFoundation] Require symfony/polyfill-php83 for json_validate() (nicolas-grekas)
 * bug #68636 [HttpFoundation] Handle unknown MIME types when guessing file extensions (malekkadri)
 * bug #68602 [HttpFoundation] URL-encode X-Sendfile paths (whoalin1)
 * bug #68596 [HttpFoundation][HttpKernel] Fix relative expiry dates during the repeated hour of a DST change (nicolas-grekas)
 * minor #68802 [HttpFoundation] Fix the empty session storage test on PHP 8.6.2 and later (mbeccati)

### HttpKernel

 * bug #69192 [HttpKernel] Fix the Content-Language header to use hyphens instead of underscores (nicolas-grekas)
 * bug #69160 [HttpKernel] Reset previous data in RouterDataCollector::collect() (prateekbhujel)
 * bug #69167 [HttpKernel] Fix `#[MapRequestPayload]` for multipart requests that have only files or an empty file input (nicolas-grekas)
 * bug #69143 [HttpKernel] Fix the vary option of `#[Cache]` being ignored when the response already has a Vary header (nicolas-grekas)
 * bug #69133 [HttpKernel] Don't restore the router context or the locales of an unfinished sub-request after another request (nicolas-grekas)
 * bug #69135 [HttpKernel] Use random bytes for each body eval boundary of HttpCache (nicolas-grekas)
 * bug #69006 [HttpKernel] Keep the response private when `#[Cache]` sets a shared max age (wachterjohannes, nicolas-grekas)
 * bug #68953 [HttpKernel] Don't let inline fragments read the body of the main request (nicolas-grekas)
 * bug #68905 [HttpKernel] Don't let HttpCache pass on requests with an invalid host or conflicting forwarded headers (wachterjohannes)
 * bug #68902 [HttpKernel] Don't forward a client whose address isn't an IP as 127.0.0.1 (wachterjohannes)
 * bug #68896 [HttpKernel] Don't store nor serve responses that vary on "*" in HttpCache (wachterjohannes)
 * bug #68898 [HttpKernel] Don't let ESI and SSI sub-requests read the body of the main request (wachterjohannes)
 * bug #68907 [HttpKernel] Key QUERY requests in HttpCache on what the backend reads from their body (wachterjohannes)
 * bug #68892 [HttpKernel] Add the Vary header of embedded responses to the main response (wachterjohannes)
 * bug #68890 [HttpKernel] Forward the request headers to the sub-requests of HttpCache (mtarld)
 * bug #68829 [HttpKernel] Fix `#[AutowireInline]` on controller arguments (nicolas-grekas)
 * bug #68676 [HttpKernel] Reuse the container rebuilt by a concurrent process when it is the same as the stale one (jcuadris)
 * bug #68661 [HttpKernel] Preserve locale in StreamedResponse callbacks (whoalin1)
 * bug #68755 [HttpKernel] Show the class of adapted bundles in the profiler's config panel (nicolas-grekas)
 * bug #68548 [HttpKernel] Collect session data in the profiler before the session is saved (lazerg)
 * bug #68544 [HttpKernel] Fix disabling value resolvers in debug mode (nicolas-grekas)
 * bug #68535 [HttpKernel] Resolve the REMOTE_ADDR trusted proxy for each main request (nicolas-grekas)
 * minor #68851 [HttpKernel] Fix invalid test fixtures (nicolas-grekas)
 * minor #68494 [HttpKernel] Fix transient failure of FragmentHandlerTest::testRender (clfer)
 * minor #68497 [HttpKernel] Move the cache and log dirs of KernelTest kernels out of the source tree (clfer)

### JsonPath

 * bug #68897 [JsonPath] Don't scan a stream once for each segment of a long path (alexandre-daubois)
 * bug #68893 [JsonPath][JsonStreamer] Don't keep streamed keys in arrays that can be made to collide (alexandre-daubois)
 * bug #68757 [JsonPath] Fix a few RFC 9535 compliance issues (nicolas-grekas)
 * bug #68615 [JsonPath] Apply child selectors to the current object or array (shuvroroy)
 * bug #68710 [JsonPath] Validate filters in selector lists (alexandre-daubois)
 * bug #68709 [JsonPath] Validate queries regardless of the document (alexandre-daubois)
 * bug #68707 [JsonPath] Reject filters with missing or invalid operands (alexandre-daubois)
 * bug #68706 [JsonPath] Ignore operators and parentheses inside string literals in filters (alexandre-daubois)
 * bug #68705 [JsonPath] Update the compliance test suite and fix the newly failing cases (alexandre-daubois)
 * bug #68708 [JsonPath] Validate every member name shorthand of a path (alexandre-daubois)
 * bug #68697 [JsonPath] Fix slices with an empty step in selector lists (leeb003)
 * bug #68560 [JsonPath] Fix parsing gaps in filters and function arguments (nicolas-grekas)
 * bug #68558 [JsonPath] Reject empty selectors and empty function arguments (lingyicute)

### JsonStreamer

 * bug #69195 [JsonStreamer] Fix reading lists in a union with dicts (nicolas-grekas)
 * bug #69174 [JsonStreamer] Fix reading unions whose types cannot be told apart at runtime (nicolas-grekas)
 * bug #68623 [JsonStreamer] Fix writing unions whose types cannot be told apart at runtime (mtarld)
 * bug #68791 [JsonStreamer] Skip the nested collections already read when splitting recursive values from streams (mtarld, nicolas-grekas)
 * bug #68760 [JsonStreamer] Fix reading Traversable collections from strings (nicolas-grekas)
 * bug #68759 [JsonStreamer] Fix reading JSON integers as float (nicolas-grekas)
 * bug #68641 [JsonStreamer] Throw JsonStreamer exceptions for invalid value object data and timezone option (mtarld)
 * bug #68632 [JsonStreamer] Wrap TypeInfo exceptions thrown when loading property metadata (mtarld)
 * bug #68630 [JsonStreamer] Throw an UnexpectedValueException when reading an invalid backed enum value (mtarld)
 * bug #68639 [JsonStreamer] Throw an UnexpectedValueException when a value transformer gets a value of the wrong type (mtarld)
 * bug #68631 [JsonStreamer] Fix reading JSON integers into unions with float (mtarld)
 * bug #68628 [JsonStreamer] Stop sharing the default directory of standalone streamers between installations (mtarld)
 * bug #68627 [JsonStreamer] Fix evaluating property accessors several times when writing (mtarld)
 * bug #68620 [JsonStreamer] Fix writing int-keyed arrays that are not lists (mtarld)
 * bug #68619 [JsonStreamer] Track the classes nested in composite types as cache resources (mtarld)
 * bug #68582 [JsonStreamer] Fix writing lists in a union with dicts (mtarld)
 * bug #68570 [JsonStreamer] Fix reading JSON objects as int-keyed arrays from streams (nicolas-grekas)
 * bug #68522 [JsonStreamer] Fix writing empty or numeric-keyed dicts in arrays with `int|string` keys (nicolas-grekas)
 * bug #68509 [JsonStreamer] Fix writing empty or numeric-keyed dicts of collections or mixed values (mtarld)
 * bug #68502 [JsonStreamer] Fix max depth checks of self-referencing objects in writer (mtarld)
 * bug #68505 [JsonStreamer] Fix writing subtypes in a union with their supertype (mtarld)

### Ldap

 * bug #69139 [Ldap] Take the user identifier from the loaded entry only (nicolas-grekas)
 * bug #69046 [Ldap] Fetch the uid key and the password attribute when extra_fields is set (nicolas-grekas)

### Lock

 * bug #68575 [Lock] Keep the fractional part of the TTL in DoctrineDbalStore (BenMacha)
 * bug #68576 [Lock] Fix CombinedStore refusing a TTL of one second (BenMacha)
 * bug #68581 [Lock] Fix DoctrineDbalStore and PdoStore expiring locks before their key (nicolas-grekas)
 * minor #69038 [Lock] Fix flaky fractional TTL test of DoctrineDbalStore (nicolas-grekas)

### Mailer

 * bug #69007 [Mailer] Keep Cc and Bcc recipients out of the To field of API transports when the envelope is set (nicolas-grekas)
 * bug #68828 [Mailer] Fix the package suggested for the MailerSend bridge (nicolas-grekas)
 * bug #68819 [Mailer] Fix MessageListener sharing its default headers between messages (nicolas-grekas)
 * bug #68812 [Mailer] Remove the X-Bus-Transport header from sent emails (nicolas-grekas)
 * bug #68773 [Mailer] Quote the names of addresses in ResendApiTransport (Kocal, nicolas-grekas)
 * bug #68769 [Mailer] Keep the Content-ID of inline parts whose name cannot be a cid in MailgunApiTransport (Kocal)
 * bug #68771 [Mailer] Keep the Content-ID of inline images whose name cannot be a cid in InfobipApiTransport (Kocal)
 * bug #68766 [Mailer][Mailchimp] Verify the webhook signature before decoding the payload (Kocal)
 * bug #68750 [Mailer] Fix SentMessage::getMessageId() when sending a raw message without a transport id (nicolas-grekas)
 * bug #68743 [Mailer] Reset the SMTP capabilities when falling back to HELO (nicolas-grekas)
 * minor #69182 [Mailer] Reset the mocked bridge factories after UnsupportedSchemeExceptionTest (nicolas-grekas)

### Messenger

 * bug #69204 [Messenger] Use the last SerializerStamp when decoding messages (malekkadri)
 * bug #68621 [Messenger] Tell apart handler services sharing a class across all the messages of a bus (mtarld)
 * bug #68655 [Messenger] Reject unserialized envelopes that hold references (wachterjohannes)
 * bug #68654 [Messenger] Refuse messages written as __PHP_Incomplete_Class in PhpSerializer (wachterjohannes)
 * bug #68774 [Messenger] Don't use the PHP serializer of the Redis extension by default in the Redis transport (wachterjohannes)
 * bug #68687 [Messenger] Fix database selection for persistent Redis connections (dalerazimov)
 * bug #68543 [Messenger] Fix `messenger:consume` ignoring arguments that match no receiver name (nicolas-grekas)
 * bug #68513 [Messenger] Report the right method when the message argument of a handler is a union of builtin types (mtarld)
 * bug #68504 [Messenger] Throw a clear exception for handlers whose message argument has an intersection type (mtarld)
 * minor #69170 [Messenger] Disable the idle timeout of the batch handlers in tests that are not about it (nicolas-grekas)
 * minor #68856 [Messenger] Fix testFlushBatchOnStop() when it runs across a second boundary (nicolas-grekas)

### Mime

 * bug #69183 [Mime] Fix sending a resource-backed RawMessage more than once (nicolas-grekas)
 * bug #69026 [Mime] Find cid references in linear time without the PCRE JIT (nicolas-grekas)
 * bug #69009 [Mime] Fix quadratic lookup of cid references when a tag has a long run of white space (nicolas-grekas)
 * bug #68614 [Mime] Leave the parts given to FormDataPart unchanged (shuvroroy)
 * bug #68606 [Mime] Decode HTML entities in DefaultHtmlToTextConverter (tilaven)

### Notifier

 * bug #68978 [Notifier] Don't put credentials in the exception messages of the LightSms bridge (nicolas-grekas)
 * bug #68982 [Notifier] Don't report an SMS as sent when the LightSms response has no error code (nicolas-grekas)
 * bug #68957 [Notifier] Don't put credentials in the exception messages of the Pushy and SmsSluzba bridges (nicolas-grekas)
 * bug #68956 [Notifier] Don't put credentials in the exception messages of the ContactEveryone, GoIp and KazInfoTeh bridges (nicolas-grekas)
 * bug #68889 [Notifier] Don't put URLs that contain credentials in exception messages (nicolas-grekas)
 * bug #68817 [Notifier][Octopush] Throw a `TransportException` when the legacy API returns an error (nicolas-grekas)

### ObjectMapper

 * bug #69165 [ObjectMapper] Fix mapping to private properties from parent classes (nicolas-grekas)
 * bug #69141 [ObjectMapper] Fix the reverse class map not applying to Doctrine proxies (nicolas-grekas)
 * bug #69140 [ObjectMapper] Fix losing same-name properties when the source is a virtual proxy (nicolas-grekas)
 * bug #69067 [ObjectMapper] Fix the same-name copy of target properties with `ReverseClassObjectMapperMetadataFactory` (nicolas-grekas)
 * bug #69053 [ObjectMapper] Fix renamed properties still being passed to the constructor argument of their original name (nicolas-grekas)
 * bug #69052 [ObjectMapper] Fix losing the value mapped to a readonly promoted property when an earlier #[Map] is skipped (nicolas-grekas)
 * bug #69050 [ObjectMapper] Don't pass properties rejected by a TargetClass condition to the constructor (nicolas-grekas)
 * bug #68979 [ObjectMapper] Read the class-level #[Map] of Doctrine proxies (soyuka)
 * bug #68618 [ObjectMapper] Fix mapping to variadic constructor arguments (shuvroroy)
 * bug #68532 [ObjectMapper] Fix the reverse class map affecting mappings to other targets (nicolas-grekas)
 * bug #68531 [ObjectMapper] Fix `#[Map(if: true)]` throwing an exception (nicolas-grekas)
 * bug #68530 [ObjectMapper] Fix `if: false` being ignored on class-level `#[Map]` attributes (nicolas-grekas)

### PhpUnitBridge

 * bug #68726 [PhpUnitBridge] Don't let Composer's cooldown block the dependencies of PHPUnit (nicolas-grekas)

### Process

 * bug #68974 [Process] Read at most 1 MiB from a pipe at once (haraldpdl, nicolas-grekas)
 * bug #68694 [Process] Fix disabling the output when open_basedir is set (Amoifr)

### PropertyAccess

 * bug #69198 [PropertyAccess] Parse property paths in linear time (nicolas-grekas)

### PropertyInfo

 * bug #68507 [PropertyInfo] Honor `type_info.aliases` in `PhpStanExtractor` (mtarld)
 * bug #68972 [PropertyInfo] Resolve PHPStan float aliases in PhpStanExtractor::getTypes() (nicolas-grekas)
 * bug #68965 [PropertyInfo] Resolve float ranges in PhpStanExtractor::getTypes() (nicolas-grekas)

### RateLimiter

 * bug #69203 [RateLimiter] Reject invalid sliding window intervals at construction (malekkadri)

### Routing

 * bug #68986 [Routing] Check path requirements like the matcher does when generating URLs (farisbasha)
 * bug #68891 [Routing] Don't let extra trailing slashes take the parameters of a shorter path (tucksaun, nicolas-grekas)
 * bug #68900 [Routing] Check encoded slashes in parameters as slashes when generating URLs (nicolas-grekas)
 * bug #68782 [Routing] Keep the order of routes sharing a variable-length requirement in compiled matchers (tucksaun)
 * bug #68611 [Routing] Ignore unrelated routes with a locale suffix during URL generation (shuvroroy)
 * bug #68523 [Routing] Don't match paths with "." or ".." segments (nicolas-grekas)

### Scheduler

 * bug #68629 [Scheduler] Fail when the name of a scheduled command cannot be determined (dbu)
 * bug #68617 [Scheduler] Distinguish periodic messages with different time bounds (shuvroroy)
 * bug #68751 [Scheduler] Fix cron messages colliding when only their timezone differs (nicolas-grekas)
 * bug #68740 [Scheduler] Make method-level `#[AsCommand]` names relative to the class-level one (nicolas-grekas)
 * bug #68573 [Scheduler] Fix multi-unit frequencies drifting across DST changes (BenMacha)
 * bug #68574 [Scheduler] Accept extra whitespace in hashed cron expressions (BenMacha)

### Security

 * bug #69184 [Security] Fix the plural of minutes in the default login link notification (nicolas-grekas)
 * bug #69156 [Security][SecurityBundle] Clear the remember-me cookies of all the firewalls of a context on logout (nicolas-grekas)
 * bug #69127 [Security][SecurityBundle] Reset the exception listeners of the firewall between requests (nicolas-grekas)
 * bug #69078 [Security] Ignore remember-me cookies sent as arrays (nicolas-grekas)
 * bug #69042 [Security] Clear pre-authenticated tokens on lazy firewalls when the request has no credentials (nicolas-grekas)
 * bug #68977 [Security] Don't let the sub-requests of HttpUtils read the body of the main request (nicolas-grekas)
 * bug #68899 [Security] Keep the usage counter of a signature until the signature expires (welcoMattic, nicolas-grekas)
 * bug #68658 [Security] Don't save the target path of subresource requests (AdzerKI)
 * bug #68780 [Security] Match a check path given as a route name only when it designates the matched route (welcoMattic, nicolas-grekas)
 * bug #68767 [Security][SecurityBundle] Encode the leading /\ of impersonation exit paths, like the leading // (nicolas-grekas)
 * minor #69082 [Security] Document that `authenticateUser()` doesn't call `checkPreAuth()` (nicolas-grekas)

### SecurityBundle

 * bug #69118 [SecurityBundle] Pass the cookie options of the firewall to a custom remember-me handler (nicolas-grekas)
 * bug #69115 [SecurityBundle] Apply the encryption options of the oidc token handler when discovery is used (nicolas-grekas)
 * bug #69041 [SecurityBundle] Restrict firewalls to their methods when they have no pattern or host (nicolas-grekas)
 * bug #68783 [SecurityBundle] Don't share the CAS token handler between firewalls (welcoMattic)
 * bug #68776 [SecurityBundle] Keep falsy allow_if values of access control rules as expressions (welcoMattic)
 * bug #68586 [SecurityBundle] Fix resetting services when the token storage is replaced (lazerg)

### Serializer

 * bug #69175 [Serializer] Fix denormalizing what normalize() writes for discriminator maps (nicolas-grekas)
 * bug #68904 [Serializer] Refuse XML comments that contain "--" or end with "-" in XmlEncoder (mtarld)
 * bug #68910 [Serializer] Apply the context and the callbacks of an attribute to other spellings of its key (mtarld, nicolas-grekas)
 * bug #68908 [Serializer] Take the attribute context into account in the cache key of children (mtarld)
 * bug #68911 [Serializer] Fix quadratic time when collecting extra attributes errors (mtarld)
 * bug #68901 [Serializer] Read the namespaces of the root node without a quadratic XPath query in XmlEncoder (mtarld)
 * bug #68814 [Serializer] Apply the nested attributes of the default context to child objects (nicolas-grekas)
 * bug #68793 [Serializer] Don't write excluded collections through another name of their adder (mtarld, nicolas-grekas)
 * bug #68792 [Serializer] Don't scan runs of separators again in the snake_case name converters (mtarld)
 * bug #68758 [Serializer] Fix XmlEncoder with keys that are not valid XML names (nicolas-grekas)
 * bug #68753 [Serializer] Fix XmlEncoder throwing on arrays under keys that are not valid element names (farisbasha)
 * bug #68746 [Serializer] Fix ignoring the max depth handler set in the default context (nicolas-grekas)
 * bug #68741 [Serializer] Fix repeated `#[Context]` attributes on a class (nicolas-grekas)
 * bug #68732 [Serializer][Validator] Handle files with an unknown MIME type (nicolas-grekas)
 * minor #68511 [Serializer] Remove unreachable code in `AbstractObjectNormalizer` and `ArrayDenormalizer` (mtarld)

### String

 * bug #69066 [String] Fix quadratic time of ensureStart() and ensureEnd() with many repetitions (nicolas-grekas)
 * bug #69048 [String] Fix quadratic time of UnicodeString::replace() and split() with many matches (nicolas-grekas)
 * bug #68855 [String] Fix singularization of cookies (bhargavjoshi1237, nicolas-grekas)
 * bug #68857 [String] Keep the case of a lowercase letter that starts an acronym in ByteString::camel() (farisbasha)

### Translation

 * bug #69205 [Translation] Align CSV dumper escaping with the loader (malekkadri)
 * bug #69178 [Translation] Fix loading XLIFF files that use a prefix for the XLIFF namespace (nicolas-grekas)
 * bug #69177 [Translation] Fix loading PO entries that mix msgstr and msgstr[N] (nicolas-grekas)
 * bug #69088 [Translation] Fix reading and writing Qt translation files (nicolas-grekas)
 * bug #69076 [Translation] Preserve ampersands in Qt translation files (ahbaqdadi)
 * bug #69043 [Translation][Lokalise] Don't send the API token to the download URL of async exports (nicolas-grekas)
 * bug #68815 [Translation] Fix moving messages to intl domains when the catalogue already has some (nicolas-grekas)
 * bug #68616 [Translation] Load Qt messages from the requested context (shuvroroy)
 * bug #68528 [Translation] Fix extracting messages when a PHP file contains a syntax error (nicolas-grekas)
 * minor #68604 [Translation] Review Korean (ko) translations (asxxb)

### Tui

 * bug #69187 [Tui] Don't run stty to read the terminal size on Windows (nicolas-grekas)
 * bug #68868 [Tui] Stop watching STDIN once it is at EOF or closed (ineersa)
 * bug #68831 [Tui] Drop invalid UTF-8 typed in `InputWidget` (nicolas-grekas)
 * bug #68731 [Tui] Don't drop output written to a non-blocking stdout (pawell67)

### TwigBridge

 * bug #68645 [TwigBridge][TwigBundle] Preserve debug:twig template discovery with decorated loaders (keulinho)

### TypeInfo

 * bug #68990 [TypeInfo] Resolve more PHPStan string types (pcbeingused33)
 * bug #68964 [TypeInfo] Resolve float ranges as float (pcbeingused33)
 * bug #68810 [TypeInfo] Leave out global type aliases that cannot be resolved (nicolas-grekas)
 * bug #68761 [TypeInfo] Fix resolving fully qualified class names without type context (nicolas-grekas)
 * bug #68537 [TypeInfo] Fix template types accepting values that their bound rejects (nicolas-grekas)
 * bug #68501 [TypeInfo] Fix `CollectionType::accepts()` consuming iterators (mtarld)

### Uid

 * bug #68568 [Uid] Reject timestamps exceeding the 48-bit limit (malekkadri)
 * minor #68674 [Uid] Fix random failure of UuidFactoryTest::testCreateTimed (clfer)

### Validator

 * bug #69138 [Validator] Make GreaterThan, LessThan and their variants fail when comparing numeric and non-numeric strings (nicolas-grekas)
 * bug #69126 [Validator] Make GreaterThan, LessThan and their variants fail on arrays, booleans and objects compared with scalars (nicolas-grekas)
 * bug #69080 [Validator] Regex bypass when match is false with too big input (vincent4vx)
 * bug #69064 [Validator] Make GreaterThan, LessThan and their variants fail when the values can't be compared (nicolas-grekas)
 * bug #69054 [Validator] Make the Range constraint fail when a limit can't be compared with the value (nicolas-grekas)
 * bug #69024 [Validator] Make the Range constraint fail when a limit is NAN (nicolas-grekas)
 * bug #69023 [Validator] Make the DivisibleBy constraint refuse NAN and INF (nicolas-grekas)
 * bug #69002 [Validator] Keep the group provider a class declares over the one it inherits (nicolas-grekas)
 * bug #69001 [Validator] Validate every value passed to validatePropertyValue() in a context (nicolas-grekas)
 * bug #69000 [Validator] Don't skip constraints when a scalar reference is found in a Traversable (nicolas-grekas)
 * bug #68999 [Validator] Make the Range constraint refuse NAN (nicolas-grekas)
 * bug #68820 [Validator] Fix Valid(traverse: false) traversing Traversable values when groups are set (nicolas-grekas)
 * bug #68756 [Validator] Fix the Turkish message for the Count divisibleBy constraint (tolgacodes-dev)
 * bug #68803 [Validator] Detect Hangul fillers and Khmer inherent vowels in NoSuspiciousCharacters (nicolas-grekas)
 * bug #68796 [Validator] Use the client name of uploaded files in violations (xabbuh, nicolas-grekas)
 * bug #68794 [Validator] Read the size of SVG images without backtracking (xabbuh)
 * bug #68801 [Validator] Detect invisible characters in NoSuspiciousCharacters (xabbuh)
 * bug #68795 [Validator] Don't decode images that are already invalid in ImageValidator (xabbuh)
 * bug #68800 [Validator] Check the format of locales before canonicalizing them (xabbuh)
 * bug #68799 [Validator] Fix quadratic time in UniqueValidator (xabbuh)
 * bug #68798 [Validator] Cascade groups that are also steps of the group sequence replacing Default (xabbuh)
 * bug #68797 [Validator] Validate the groups that follow a group sequence on their own node (xabbuh)
 * bug #68500 [Validator] Fix `PropertyInfoLoader` auto-mapping of unions mixing scalar and non-scalar types (mtarld)

### Webhook

 * bug #68715 [Webhook] Verify the signature before decoding the payload (benoitbauchet)

### WebLink

 * bug #68768 [WebLink] Parse Link headers in linear time (Spomky, nicolas-grekas)
 * bug #68778 [WebLink] Keep link targets, rels and attribute values inside their delimiters (Spomky)

### WebProfilerBundle

 * bug #68872 [WebProfilerBundle] Fix the mailer panel crashing on a message without body (whoalin1)
 * bug #68564 [WebProfilerBundle] Keep the flashes of intercepted redirects (nicolas-grekas)
 * bug #68563 [WebProfilerBundle] Don't drop the flashes added by intercepted redirects (nicolas-grekas)

### Workflow

 * bug #68577 [Workflow] Pass the context to getMarking() in TraceableWorkflow (BenMacha)
 * bug #68579 [Workflow] Fix linkStyle indexes in MermaidDumper when arcs are merged (BenMacha)
 * bug #68578 [Workflow] Fix GuardListener without a role hierarchy (BenMacha)

### Yaml

 * bug #69189 [Yaml] Fix several parsing and dumping edge cases (nicolas-grekas)
 * bug #68862 [Yaml] Throw ParseException when a merge key's anchored block is not a mapping (viftode4)
 * bug #68850 [Yaml] Fix decoding `!!binary` payloads that look like other scalars (nicolas-grekas)
 * bug #68734 [Yaml] Fix parsing quoted `!php/const` and `!php/enum` keys in inline mappings (nicolas-grekas)
 * bug #68729 [Yaml] Dump nulls in inline sequences as null with DUMP_NULL_AS_EMPTY (farisbasha)
 * bug #68610 [Yaml] Parse binary mapping keys in inline mappings (mokshupadhyay)
 * bug #68542 [Yaml] Fix multi-line root scalars ignoring the parse flags (nicolas-grekas)

### Other

 * bug #68838 Fix the hardening-test check missing properties typed `string` (nicolas-grekas)
 * minor #68718 Bump zizmorcore/zizmor-action from 0.8.1 to 0.9.2 in the github-actions group (dependabot[bot])
 * minor #68728 Sync the Dependabot config with the maintained branches (nicolas-grekas)
 * minor #68520 Give test files a stable temp path per checkout and keep them out of the source tree (nicolas-grekas)

## 8.1.13 (2026-11-27)

### BrowserKit

 * bug #68478 [BrowserKit] Fix meta refresh parsing to follow the HTML spec (nicolas-grekas)
 * bug #68434 [BrowserKit] Strip tabs and newlines from meta refresh URLs (tandrezone)
 * bug #68433 [BrowserKit] Make `CookieJar` match cookie domains case-insensitively (tandrezone)

### Cache

 * bug #68477 [Cache] Fix NullAdapter and commit() failing on an uninitialized lazy ghost (nicolas-grekas)
 * bug #68456 [Cache] Fix ChainAdapter failing on an uninitialized lazy ghost (lazerg)
 * minor #68475 [Cache] Use attributes to skip ChainAdapterLazyGhostTest before PHP 8.4 (nicolas-grekas)

### DependencyInjection

 * bug #68415 [DependencyInjection] Compare service IDs strictly when resolving circular references (malekkadri)

### ExpressionLanguage

 * bug #68481 [ExpressionLanguage] Fix compiling an unknown name followed by `??` inside an operation (nicolas-grekas)
 * bug #68476 [ExpressionLanguage] Fix dumping nodes that don't parse back to the same expression (nicolas-grekas)
 * bug #68449 [ExpressionLanguage] Preserve hash keys when dumping array nodes (malekkadri)
 * bug #68416 [ExpressionLanguage] Preserve numeric strings when dumping constants (malekkadri)

### Filesystem

 * bug #68460 [Filesystem] Match complete extensions in Path::getFilenameWithoutExtension() (ahbaqdadi)

### Finder

 * bug #68468 [Finder] Recognize missing PCRE pattern modifiers (malekkadri)

### Form

 * minor #68419 [Form][Security][Validator] Add Standard Moroccan Amazigh (zgh) translations (malekkadri)

### HtmlSanitizer

 * bug #68441 [HtmlSanitizer] Reject relative URLs with a colon in the first path segment when parsing (vasikmansuri)

### HttpClient

 * bug #68431 [HttpClient] Don't cache responses canceled before their body was received (Tiriel, nicolas-grekas)

### HttpFoundation

 * bug #68472 [HttpFoundation] Match query parameter names regardless of order (malekkadri)
 * bug #68453 [HttpFoundation] Reject non-integer CIDR netmasks in IpUtils (bsulyan)
 * bug #68414 [HttpFoundation] Handle zero filter flags in InputBag and ParameterBag (malekkadri)
 * bug #68424 [HttpFoundation] Clear cookies when replacing headers in ResponseHeaderBag (bsulyan)

### Mailer

 * bug #68471 [Mailer] Fix inline images referenced by Content-ID in the MailPace, Infobip and Mailomat transports (nicolas-grekas)
 * bug #68454 [Mailer][Mailgun] Fix rewriting cid references of inline parts with a Content-ID for Mailgun (jkabat)

### Notifier

 * minor #68451 [Notifier][Mercure] Add support for Mercure 0.10 (dunglas)
 * minor #68442 [Notifier][Bluesky] Remove duplicated `keywords` in the `composer.json` file (kevinonthebit)

### PropertyAccess

 * bug #68458 [PropertyAccess] Preserve escaped elements when resolving parent paths (malekkadri)

### Serializer

 * bug #68473 [Serializer] Fix denormalizing XML and CSV numbers into `int|float` and `int` properties (nicolas-grekas)
 * bug #68448 [Serializer] Keep JSON integers as int when the union also accepts int (cestercian)
 * bug #68428 [Serializer] Read the current value with deep_object_to_populate when there is no property type extractor (dhrupo)
 * bug #68426 [Serializer] Fix denormalizing inherited private properties (Tong-bit-art)
 * bug #68427 [Serializer] Validate target type before data in NumberNormalizer::denormalize() (bsulyan)

### Stopwatch

 * bug #68450 [Stopwatch] Preserve explicit zero section origin (malekkadri)

### String

 * bug #68432 [String] Fix quadratic running time in snake() on long uppercase runs (irfanm96)

### Yaml

 * bug #68445 [Yaml] Dump floats without losing precision (bardrop)

## 8.1.12 (2026-11-25)

### Asset

 * bug #68401 [Asset] Preserve zero-valued paths in asset URLs (shuvroroy)

### AssetMapper

 * bug #68281 [AssetMapper] Fix detecting imports in JavaScript files (nicolas-grekas)
 * bug #68204 [AssetMapper][Messenger][Translation][TwigBridge] Escape values in text output and write JSON raw in commands (prateekbhujel)
 * bug #68081 [AssetMapper] Fix comparing 0.x and pre-release versions in `importmap:outdated` and `importmap:audit` (nicolas-grekas)
 * bug #68076 [AssetMapper] Compare pre-releases in importmap:outdated (Amoifr)
 * minor #68056 [AssetMapper] Backdate the meta file too in `CachedMappedAssetFactoryTest` (nicolas-grekas)

### BrowserKit

 * bug #68061 [BrowserKit][HttpClient] Don't send credentials to other origins on redirects (nicolas-grekas)

### Cache

 * bug #68361 [Cache] Add support for relay 0.62 (nicolas-grekas)
 * bug #68129 [Cache][FrameworkBundle] Fix async recomputation for chains and decorated pools (X-Coder264)
 * bug #68123 [Cache] Check cache keys even when assertions are disabled (nicolas-grekas)
 * bug #68091 [Cache] Fix ChainAdapter losing the expiry of items propagated from FilesystemAdapter (skybleak333)
 * bug #68090 [Cache] Fix items without expiry read back as expiring in 2090 (skybleak333)
 * bug #68113 [Cache][Messenger][Notifier] Fix AMQP, Memcached, Ntfy and Spot-Hit misreading DSN option values (nicolas-grekas)
 * bug #68047 [Cache][Messenger] Fix Redis connections and the Beanstalkd transport reading invalid option values as 0 or false (nicolas-grekas)
 * bug #68039 [Cache][Messenger] Fix Redis connections and Messenger transports misreading integer and boolean options (nicolas-grekas)
 * bug #68038 [Cache][HttpFoundation][Lock] Fix memcached items with a TTL ending after 2038 expiring at once (nicolas-grekas)
 * bug #67850 [Cache] Declare the temporary tag set as KEYS[2] in RedisTagAwareAdapter::doInvalidate() (srebb)
 * bug #67864 [Cache] Fix fetching long keys with MemcachedAdapter::getItems() (lazerg)
 * minor #68223 [Cache] Fix dead phpredis and predis links in comments (farisbasha)

### CI

 * minor #67930 [CI] Add the repository of patched packages to components that declare their own repositories (nicolas-grekas)

### Config

 * bug #67977 [Config][Routing] Fix excluded paths in XML route imports and in `GlobResource` ids (nicolas-grekas)
 * bug #67952 [Config] Fix DirectoryResource checking the parent directory on Windows (nicolas-grekas)
 * bug #67927 [Config] Fix EnumNode error messages for INF, NAN and enum cases without a backing value (nicolas-grekas)
 * bug #67911 [Config] Do not treat NAN as a placeholder (haraldpdl)

### Console

 * bug #68398 [Console] Allow zero as table padding character (malekkadri)
 * bug #68382 [Console] Fix handling of zero option shortcuts (malekkadri)
 * bug #68376 [Console] Restore formatter decoration state on exceptions (malekkadri)
 * bug #68381 [Console] Retry alarms that interrupt an autoload instead of wrapping the autoloader (nicolas-grekas)
 * bug #68314 [Console] Fix "Class not found" when a signal handler needs a class being autoloaded (Inf1mum)
 * bug #68332 [Console] Fix how date arguments and options are resolved (nicolas-grekas)
 * bug #68284 [Console] Fix `#[AskChoice]` on `#[MapInput]` properties (nicolas-grekas)
 * bug #68283 [Console] Fix `#[Ask]` on `#[MapInput]` properties and out-of-range `bool|int` options (nicolas-grekas)
 * bug #68282 [Console] Fix validation of int-backed enums and numeric union options in invokable commands (prateekbhujel)
 * bug #68265 [Console] Fix the symfony/polyfill-php85 requirement and add tests for CombinedOutput (pawell67)
 * bug #68258 [Console] Fix default values of promoted properties in `#[MapInput]` DTOs (pawell67)
 * bug #68237 [Console] Fix hydrating readonly properties of `#[MapInput]` DTOs (nicolas-grekas)
 * bug #68216 [Console] Fix `InputFile` with `file://` URIs that contain `%5C` or a host name (nicolas-grekas)
 * bug #68188 [Console][Translation][TwigBridge][Yaml] Escape file names and messages in the output of the lint commands (nicolas-grekas)
 * bug #68179 [Console] Fix file:// URI handling in InputFile (Tong-bit-art)
 * bug #67934 [Console] Fix formatting and wrapping text with escaped tag delimiters (nicolas-grekas)
 * bug #67903 [Console] Fix wrapping escaped tags and text wider than 138 columns (nicolas-grekas)
 * bug #67897 [Console] Fix the width of tags and URLs when wrapping text (nicolas-grekas)
 * bug #67890 [Console] Count wide characters as two columns when wrapping and truncating (b84330808)
 * minor #68342 [Console] Fix the `tty` group of `TerminalInputHelperTest` (nicolas-grekas)

### DependencyInjection

 * bug #68399 [DependencyInjection] Handle invalid integer-backed enum env values (malekkadri)
 * bug #68392 [DependencyInjection] Preserve falsy query strings in env processor (malekkadri)
 * bug #68380 [DependencyInjection] Reset non-empty parameter metadata when clearing ParameterBag (malekkadri)
 * bug #68379 [DependencyInjection] Preserve trailing newlines when resolving parameters (malekkadri)
 * bug #68277 [DependencyInjection] Fix checking the type of env placeholders coming from extension configs (pawell67)
 * bug #68236 [DependencyInjection] Make `ResolveNoPreloadPass` iterative (nikophil)
 * bug #68212 [DependencyInjection] Don't keep the container in `AttributeAutoconfigurationPass` after processing (nicolas-grekas)
 * bug #67976 [DependencyInjection][Routing] Track the glob resource of `import()` so new files are detected (abp002)
 * bug #67970 [DependencyInjection] Fix `parent::buildContainer()` tracking the default `bundles.php` of a `MicroKernelTrait` kernel (nicolas-grekas)
 * bug #67938 [DependencyInjection][HttpKernel] Fix type-hinting `file_locator` and `services_resetter` with their deprecated HttpKernel types (nicolas-grekas)

### DoctrineBridge

 * security #cve-2026-133759 [DoctrineBridge] Refuse the copies of previous remember-me tokens as series, and delete them with their token (nicolas-grekas)
 * bug #68295 [DoctrineBridge] Filter invalid GUID values only on platforms with a native GUID type (prateekbhujel)
 * bug #68142 [DoctrineBridge] Fix UniqueEntity default error path when fields is a mapping (lazerg)
 * minor #68104 [DoctrineBridge] Use the schema editor API of Doctrine ORM in tests (nicolas-grekas)

### ExpressionLanguage

 * security #cve-2026-134791 [ExpressionLanguage] Lex comments in linear time (nicolas-grekas)
 * security #cve-2026-133760 [ExpressionLanguage] Check the nesting level of short ternaries in linear time (nicolas-grekas)

### Filesystem

 * bug #68394 [Filesystem] Handle scheme-only paths in Path::getRoot() (malekkadri)
 * bug #68374 [Filesystem] Fix Path::changeExtension() for zero extensions (malekkadri)

### Finder

 * bug #68385 [Finder] Fix case-insensitive date comparison operators (malekkadri)
 * bug #67926 [Finder] Fix Glob::toRegex() when the delimiter is a slash (nicolas-grekas)
 * bug #67915 [Finder] Fix three bracket expressions Glob::toRegex() gets wrong (KalimeroMK)

### Form

 * bug #68405 [Form] Preserve four-digit years when transforming ISO weeks (shuvroroy)
 * bug #68404 [Form] Reject zero-valued date fields in DateTimeToArrayTransformer (malekkadri)
 * bug #68372 [Form][Security] Fix inaccurate Arabic translations (malekkadri)
 * bug #68288 [Form] Fix losing digits when rounding big numbers (nicolas-grekas)
 * bug #68286 [Form] Accept integer limits in localized number transformers (ahbaqdadi)
 * bug #68276 [Form][HttpKernel][Intl][JsonStreamer][Serializer] Fix ValueError on date and timezone strings that contain a null byte (nicolas-grekas)
 * bug #68231 [Form][FrameworkBundle][Messenger] Escape user data and write raw dumps in console commands (prateekbhujel)
 * bug #68218 [Form] Don't submit a form with an empty name when the request contains none of its fields (nicolas-grekas)
 * bug #68215 [Form] Resolve the false value of missing checkboxes in Form::submit() (alexandre-castelain)
 * bug #67962 [Form] Review Macedonian (mk) translations (KalimeroMK)
 * bug #67865 [Form] Let a validation_groups callable return false to disable validation (KalimeroMK)
 * minor #68412 [Form][Security][Validator] Add Tajik (tg) translations (ismoil77)
 * minor #68407 [Form] Update Tagalog (tl) validator translations (edmer664)
 * minor #68329 [Form][Security][Translation][Validator] Move the mixed-alphabet check to translation-status.php (nicolas-grekas)
 * minor #68296 [Form][Security][Validator] Fix letters from another alphabet in el, mn and uk translations (bardrop, nicolas-grekas)
 * minor #68319 [Form][Validator] Refine Czech validation messages (hrabosh)
 * minor #68289 [Form][Validator] Review Hebrew (he) translations (oriko9)
 * minor #68269 [Form][Security][Validator] Review Basque (eu) translations (ikerib)
 * minor #68222 [Form][Security][Validator] Review Portuguese (pt) translations (TiagoCruz1224)
 * minor #68151 [Form][Validator] Review Uzbek (uz) translations (turgunovabb)
 * minor #68071 [Form][Validator] Review Hungarian translations (connorhu)
 * minor #67989 [Form][Validator] Review Catalan (ca) translations (Victor-369)
 * minor #67866 [Form] Review Bulgarian (bg) translations (alkinbg)

### FrameworkBundle

 * security #cve-2026-133762 [FrameworkBundle] Use the CLI error renderer only in debug mode (nicolas-grekas)
 * security #cve-2026-133747 [FrameworkBundle] Keep the options of scoped HTTP clients in their scope when caching is enabled (nicolas-grekas)
 * security #cve-2026-133745 [FrameworkBundle][Routing] Don't let router redirects send paths that start with // to another host (nicolas-grekas)
 * bug #68310 [FrameworkBundle] Fix `debug:config` when booting the kernel copy rebuilds the container (haraldpdl)
 * bug #68243 [FrameworkBundle][TwigBridge] Fix the JSON and YAML output of `debug:config <name> <path>` and escape values in `debug:twig` (nicolas-grekas)
 * bug #68162 [FrameworkBundle] Use the share directory for file sessions (nicolas-grekas)
 * bug #68112 [FrameworkBundle] Give the test session listener the same services as the real one (nicolas-grekas)
 * bug #68065 [FrameworkBundle][HttpClient] Match scopes against the URL without its userinfo (nicolas-grekas)
 * minor #67971 [FrameworkBundle] Restore the `APP_*_DIR` server variables set by `MicroKernelTraitTest` (nicolas-grekas)

### GHA

 * minor #68270 [GHA] Disable opcache in the CLI of the Windows all-extensions job (nicolas-grekas)

### HtmlSanitizer

 * security #cve-2026-133756 [HtmlSanitizer] Strip the whitespace that browsers skip before the time of a meta refresh (nicolas-grekas)
 * bug #67886 [HtmlSanitizer] Don't treat elements and attributes that act on the page as safe (nicolas-grekas)
 * bug #67885 [HtmlSanitizer] Block `html` and `body` in `allowSafeElements()` and don't let links expose `window.opener` (nicolas-grekas)
 * bug #67879 [HtmlSanitizer] Don't treat `link`, `meta`, `plaintext` and `referrerpolicy` as safe (nicolas-grekas)

### HttpClient

 * security #cve-2026-133750 [HttpClient] Take the options set with withOptions() into account in CachingHttpClient (nicolas-grekas)
 * security #cve-2026-134792 [HttpClient] Read HTTP_PROXY from the environment, not from $_SERVER, on the CLI (nicolas-grekas)
 * security #cve-2026-133758 [HttpClient] Let the client decorated by NoPrivateNetworkHttpClient apply its own default options (nicolas-grekas)
 * security #cve-2026-133757 [HttpClient] Don't let decorated clients add their default credentials to cross-origin redirects of NoPrivateNetworkHttpClient (nicolas-grekas)
 * bug #68406 [HttpClient] Set redirect_url on mocked redirect responses (nicolas-grekas)
 * bug #68356 [HttpClient] Fix CachingHttpClient letting cached chunks expire before their metadata (nicolas-grekas)
 * bug #68354 [HttpClient] Treat incomplete cached responses as cache misses (andreybolonin)
 * bug #68248 [HttpClient] Don't send the fragment of URLs to proxies with NativeHttpClient (nicolas-grekas)
 * bug #68198 [HttpClient] Fix memory leak in AmpHttpClient when responses are canceled (nicolas-grekas)
 * bug #68130 [HttpClient] Don't send an event source request again when its method is not idempotent (skybleak333)
 * bug #68131 [HttpClient] Fix parsing an SSE event with an empty type or an empty first data line (skybleak333)
 * bug #68128 [HttpClient] Fix CurlHttpClient resending request bodies on redirects (nicolas-grekas)
 * bug #68125 [HttpClient] Read Retry-After dates as HTTP-dates in RetryableHttpClient (nicolas-grekas)
 * bug #68094 [HttpClient] Fix taking invalid HTTP dates for valid ones (skybleak333)
 * bug #68120 [HttpClient] Don't report the user info of URLs (nicolas-grekas)
 * bug #68109 [HttpClient] Fix CachingHttpClient failing to stream `no-store` requests together with other requests (nicolas-grekas)
 * bug #68114 [HttpClient] Fix AmpHttpClient sending `Content-Length: 0` for pipe bodies (nicolas-grekas)
 * bug #68095 [HttpClient] Fix sending an empty body when a stream body is sent again (skybleak333, nicolas-grekas)
 * bug #68093 [HttpClient] Fix CachingHttpClient::stream() yielding a stream instead of its chunks (skybleak333)
 * bug #67925 [HttpClient] Keep the response decorated by TraceableResponse usable until it is freed (lazerg)
 * bug #67922 [HttpClient] Fix the allow list of NoPrivateNetworkHttpClient letting its whole address family through (nicolas-grekas)
 * bug #67859 [HttpClient] Reject `CURLOPT_COOKIE` and `CURLOPT_UNRESTRICTED_AUTH` in `extra.curl` (nicolas-grekas)
 * bug #67851 [HttpClient] Fix an inverted check in `AmpResolverV5::query()` (nicolas-grekas)
 * bug #67842 [HttpClient][Validator] Add the deprecated IPv6 site-local range to the private subnets (nicolas-grekas)
 * bug #67849 [HttpClient] Fix a typo in NoPrivateNetworkHttpClient (Jontsa)
 * bug #67858 [HttpClient] Use the first `Location` header in CurlHttpClient, like curl does (nicolas-grekas)
 * minor #68318 [HttpClient] Mark the pause-during-body test of AmpHttpClient as transient on Windows (clfer)
 * minor #68316 [HttpClient] Skip CurlHttpClientTest::testTimeoutOnDestruct on Windows (clfer)
 * minor #68245 [HttpClient] Fix a max_duration test that fails on slow machines (nicolas-grekas)
 * minor #68202 [HttpClient] Pause the max-duration test well past its limit, so that a slow machine is not taken for a wait on the pause (phcorp)
 * minor #68159 [HttpClient] Let the test suite run on another port so that several runs can work in parallel (nicolas-grekas)
 * minor #68102 [HttpClient] Document that the proxy must block private destinations behind NoPrivateNetworkHttpClient (nicolas-grekas)
 * minor #68119 [HttpClient] Fix testing redirects with user info on libcurl < 8.23 (nicolas-grekas)
 * minor #67870 [HttpClient] Conflict with amphp/amp < 3.0.1, whose weakClosure() breaks on PHP 8.4 (phcorp)

### HttpFoundation

 * security #cve-2026-133748 [HttpFoundation] Match IPv4-mapped addresses against IPv4 subnets in IpUtils::checkIp() (nicolas-grekas)
 * security #cve-2026-133743 [HttpFoundation][HttpKernel] Trust 127.0.0.1 only for the requests built by SubRequestHandler (nicolas-grekas)
 * bug #68388 [HttpFoundation] Reset cache-control directives when replacing headers (malekkadri)
 * bug #68373 [HttpFoundation] Fix AcceptHeaderItem parsing of empty input (malekkadri)
 * bug #68371 [HttpFoundation] Fix Request::getRequestUri() for an absolute URL without a path (lazerg)
 * bug #68290 [HttpFoundation] Anonymize bracketed scoped IPv6 addresses (ahbaqdadi)
 * bug #68287 [HttpFoundation] Fix UriSigner dropping the "@" when the user is "0" (nicolas-grekas)
 * bug #68285 [HttpFoundation] Preserve network-path URLs when signing URIs (ahbaqdadi)
 * bug #68121 [HttpFoundation] Parse HTTP dates as RFC 9110 says (nicolas-grekas)
 * bug #67921 [HttpFoundation] Check IPv4-mapped, 6to4, Teredo and NAT64 addresses as their IPv4 address in IpUtils::isPrivateIp() (nicolas-grekas)
 * bug #67874 [HttpFoundation] Cap the size of the cache of IpUtils (nicolas-grekas)
 * minor #68227 [HttpFoundation] Fix the dead OWASP cheat sheet link in JsonResponse (farisbasha)

### HttpKernel

 * bug #68262 [HttpKernel] Fix `#[MapQueryParameter]` throwing on an invalid Uid (anthonyhacart)
 * bug #68165 [HttpKernel] Limit IPv6 clients by their /64 network in the default #[RateLimit] key (jack-worman)
 * bug #68161 [HttpKernel] Accept JSON and XML media type variants in `#[MapRequestPayload]` (nicolas-grekas)
 * bug #67985 [HttpKernel] Normalize percent-encoding in the default #[RateLimit] key (jack-worman)
 * bug #67966 [HttpKernel] Fix the bundle cache dumped by `parent::dumpContainer()` in a `MicroKernelTrait` kernel (lazerg)
 * bug #67950 [HttpKernel] Fix HttpCache serving must-revalidate responses stale while another process revalidates them (nicolas-grekas)
 * bug #67949 [HttpKernel] Fix the HttpCache lock being released when another process stores the same URL (nicolas-grekas)
 * bug #67946 [HttpKernel] Fix HttpCache serving a 503 after validating a no-cache entry when the cache is locked (nicolas-grekas)
 * bug #67944 [HttpKernel] Release the cache lock when a revalidated response is not stored (KalimeroMK)
 * bug #67847 [HttpKernel][Security] Split methods on commas in `#[IsGranted]`, `#[IsCsrfTokenValid]` and `#[IsSignatureValid]` (nicolas-grekas)
 * minor #68321 [HttpKernel] Fix transient failure of InlineFragmentRendererTest (clfer)
 * minor #68249 [HttpKernel] Fix transient failures in ResponseCacheStrategyTest (nicolas-grekas)
 * minor #68244 [HttpKernel][SecurityBundle] Make time-dependent tests independent of second boundaries (nicolas-grekas)

### JsonPath

 * security #cve-2026-133744 [JsonPath] Bound the work and the length of queries (nicolas-grekas)
 * bug #68268 [JsonPath] Fix comparisons and function arguments to follow RFC 9535 (nicolas-grekas)
 * bug #68267 [JsonPath] Fix comparing absolute queries that select objects in filters (pawell67)
 * bug #68266 [JsonPath] Don't consider null and absent values as equal to 0 (pawell67)

### JsonStreamer

 * bug #68352 [JsonStreamer][PropertyAccess] Fix reading and writing virtual hooked properties (nicolas-grekas)
 * bug #68343 [JsonStreamer] Write dicts of scalars as JSON objects (nicolas-grekas)
 * bug #68336 [JsonStreamer] Do not use json_encode() for non-array iterables (prateekbhujel)
 * bug #68335 [JsonStreamer] Fix encoding numeric string keys in dict collections (prateekbhujel)
 * bug #68004 [JsonStreamer] Stop expanding generic types that get too long (nicolas-grekas)
 * bug #67933 [JsonStreamer][TypeInfo] Keep list shapes as lists (nicolas-grekas)
 * bug #67932 [JsonStreamer][TypeInfo] Fix resolving unions that repeat the same type (nicolas-grekas)
 * bug #67931 [JsonStreamer] Resolve the templates of nested generic types (nicolas-grekas)
 * bug #67901 [JsonStreamer] Resolve the templates of inherited properties when the streamed class is not generic (nicolas-grekas)
 * bug #67855 [JsonStreamer] Resolve the templates of inherited properties through ``@extends`` tags (nicolas-grekas)

### Lock

 * bug #68333 [Lock] Wrap store exceptions thrown by `exists()` in `Lock::release()` (dmitryuk)
 * bug #68197 [Lock] Fix the Oracle clock of DoctrineDbalStore and PdoStore counting the time of day twice (nicolas-grekas)
 * bug #68174 [Lock] Fix the MySQL clock of DoctrineDbalStore and PdoStore jumping an hour when DST ends (jack-worman)
 * bug #68041 [Lock] Fix MemcachedStore with keys that memcached rejects (nicolas-grekas)
 * bug #68037 [Lock][Semaphore] Fix RedisStore taking Predis error replies for a success (nicolas-grekas)
 * bug #68029 [Lock] Fix RedisStore taking Predis error replies for a success (skybleak333)
 * bug #68028 [Lock] Fix MemcachedStore locks with a TTL longer than 30 days expiring at once (skybleak333)
 * bug #68027 [Lock] Fix MongoDbStore::exists() failing before the store connected (skybleak333)
 * bug #67996 [Lock] Fix the PostgreSQL stores inheriting the locks of freed connections (nicolas-grekas)
 * bug #67994 [Lock] Fix DoctrineDbalPostgreSqlStore refusing locks after the session is lost (skybleak333)
 * minor #68080 [Lock] Freeze the clock in `KeyTest` (nicolas-grekas)

### Mailer

 * security #cve-2026-133755 [Mailer] Refuse to start TLS when the server sends data before the handshake (nicolas-grekas)
 * security #cve-2026-133751 [Mailer] Make `require_tls` resist a man in the middle (nicolas-grekas)
 * bug #68111 [Mailer][Sweego] Do not send Bcc addresses as a header (nicolas-grekas)
 * bug #68100 [Mailer][AhaSend] Do not send Bcc addresses as a header (Sameer1122)
 * bug #68084 [Mailer][Postal] Keep the display names of the addresses (abp002)
 * bug #68062 [Mailer] Require TLS when bridges connect with STARTTLS (nicolas-grekas)
 * bug #68044 [Mailer][AhaSend] Use the Message-ID header as the id of messages sent over SMTP (nicolas-grekas)
 * bug #67978 [Mailer][AhaSend] Call api.ahasend.com for the API (Sameer1122)
 * bug #67980 [Mailer] Don't take a word of the SMTP reply as the message id (nicolas-grekas)

### Messenger

 * bug #68393 [Messenger] Preserve millisecond precision in DelayStamp::delayFor() and delayUntil() (malekkadri)
 * bug #68224 [Messenger] Reset Redis receiver state when closing (dalerazimov)
 * bug #68205 [Messenger] Keep plus signs in the vhost of AMQP DSNs (nicolas-grekas)
 * bug #68200 [Messenger] Make `messenger:stop-workers` fail when the stop signal can't be saved (javiereguiluz)
 * bug #68012 [Messenger] Close the `CloseableTransportInterface`s when the worker stops (wikando-ck)
 * bug #68043 [Messenger] Fix the Redis transport ignoring the `cluster` option (nicolas-grekas)
 * bug #68013 [Messenger] Fix LISTEN/NOTIFY with the DBAL pgsql driver (FluffyDiscord)
 * bug #68017 [Messenger] Fix the Redis keepalive check comparing milliseconds with seconds (skybleak333)
 * bug #67993 [Messenger] Keep alive the fetched messages that wait for their turn (skybleak333)
 * bug #67912 [Messenger] Stop the worker when a signal arrives before it is created (haraldpdl)

### Mime

 * bug #68403 [Mime] Preserve zero-valued names when building MIME messages (malekkadri)
 * bug #68384 [Mime] Preserve zero-valued stream bodies in TextPart (malekkadri)
 * bug #67871 [Mime] Fix SMimeSigner splitting a CRLF across chunk boundaries (w3dev-dk)
 * minor #68325 [Mime] Fix AddressTest with egulias/email-validator 4.0.5 (phcorp)

### Notifier

 * bug #68326 [Notifier][Bluesky] Fix overlapping facets and mentions detected inside email addresses (nicolas-grekas)
 * bug #68324 [Notifier][Bluesky] Fix mentions and links at the start of the text not being detected (thejesh23)
 * bug #68116 [Notifier] Fix the Ntfy and Spot-Hit transports misreading `secureHttp` and `smslongnbr` (nicolas-grekas)
 * bug #68105 [Notifier][Brevo] Use the non-deprecated transactionalSMS/send endpoint (amenophis)
 * bug #68103 [Notifier][MicrosoftTeams] Fix text-only messages sent to Workflows webhooks and document their setup (nicolas-grekas)
 * minor #68220 [Notifier] Update dead Engagespot and Plivo documentation links (farisbasha)

### ObjectMapper

 * bug #68341 [ObjectMapper] Fix mapping write-only virtual properties and nested targets that extend internal classes (nicolas-grekas)
 * bug #68118 [ObjectMapper] Fix unmapped source properties being read needlessly (GaryPEGEOT)
 * bug #67889 [ObjectMapper] Fix mapping nested objects into properties typed self or parent (alexisLefebvre)

### PhpUnitBridge

 * minor #68211 [PhpUnitBridge] Limit how many suites run at once on the Windows CI (nicolas-grekas)

### Process

 * bug #68306 [Process] Never generate an all-digit env var name on Windows (linzch3)

### PropertyAccess

 * bug #68340 [PropertyAccess][PropertyInfo] Handle write-only virtual hooked properties (prateekbhujel)
 * bug #68278 [PropertyAccess] Fix double periods in the messages of exceptions about non-writable properties (pawell67)
 * bug #68264 [PropertyAccess] Throw NoSuchPropertyException when writing a property that is not publicly writable (pawell67)
 * bug #67902 [PropertyAccess] Limit the caches that grow with the input (nicolas-grekas)
 * minor #67937 [PropertyAccess][Serializer] Declare the return type of __set() in tests (nicolas-grekas)

### PropertyInfo

 * bug #68353 [PropertyInfo] Fix `PhpDocExtractor` reading `iterable<K, V>` and pseudo types as class names (nicolas-grekas)
 * bug #68294 [PropertyInfo] Limit the caches that grow with the input (nicolas-grekas)
 * bug #68261 [PropertyInfo] Fix getWriteInfo() returning the adder/remover for a singular property (cestercian)
 * bug #68271 [PropertyInfo] Fix `getWriteInfo()` for non-public properties of classes that define `__set()` (nicolas-grekas)
 * bug #68006 [PropertyInfo][TypeInfo] Don't throw on docblock types with invalid array keys (nicolas-grekas)
 * bug #67958 [PropertyInfo] Fix reading the PHPDoc of abstract trait methods after a docblock on the `use` statement (nicolas-grekas)
 * bug #67956 [PropertyInfo] Fix reading the PHPDoc of trait members and of inherited promoted properties (nicolas-grekas)
 * bug #67948 [PropertyInfo] Fix resolving the PHPDoc types of trait methods and of classes using traits (nicolas-grekas)
 * bug #67942 [PropertyInfo] Fix resolving the PHPDoc types of trait methods (nicolas-grekas)
 * bug #67943 [PropertyInfo] Preserve inherited templates in trait contexts (X-Coder264)
 * bug #67935 [PropertyInfo] Fix resolving `self`, `static`, `parent` and `$this` with `getType()` and `getTypeFromConstructor()` (nicolas-grekas)

### PsrHttpMessageBridge

 * bug #68364 [PsrHttpMessageBridge] Don't read the stream of an uploaded file that has an upload error (vasikmansuri)

### RateLimiter

 * bug #68057 [RateLimiter] Fix `RateLimit::wait()` for delays over 35 minutes on 32-bit platforms (nicolas-grekas)
 * bug #68040 [RateLimiter] Fix CompoundLimiter telling to retry before all its limiters accept the hit again (nicolas-grekas)
 * bug #68021 [RateLimiter] Fix SlidingWindowLimiter letting reservations through faster than the limit (skybleak333)
 * bug #68019 [RateLimiter] Fix TokenBucketLimiter counting the wait for the next tokens from now (skybleak333)
 * bug #68016 [RateLimiter] Fix CompoundLimiter accepting a hit that one limiter refused (skybleak333)

### Routing

 * security #cve-2026-133754 [Routing] Reject host parameters that contain forbidden characters (nicolas-grekas)
 * security #cve-2026-133746 [Routing] Don't let generated URLs point to another host (nicolas-grekas)
 * bug #68396 [Routing] Compare alias names strictly when detecting circular references (malekkadri)
 * bug #68383 [Routing] Preserve explicit ports for case-insensitive URI schemes (malekkadri)
 * bug #68018 [Routing] Fix compiled matchers accepting extra trailing slashes on static routes (nicolas-grekas)
 * bug #68003 [Routing] Use the host value of variables that are both in the host and the path in compiled matchers (nicolas-grekas)
 * bug #68014 [Routing] Fix the order of routes with host variables in compiled matchers (nicolas-grekas)
 * bug #68002 [Routing] Make named groups in requirements non-capturing, like unnamed ones (nicolas-grekas)
 * bug #67929 [Routing] Prevent `{_route}` host placeholders from matching the path in compiled matchers (nicolas-grekas)

### Runtime

 * bug #68107 [Runtime] Reset the memory peak between FrankenPHP worker requests (polem)

### Scheduler

 * bug #68323 [Scheduler] Fix the "nth weekday" cron syntax being treated as a hashed expression (thejesh23)
 * bug #68089 [Scheduler] Fix a message added to a running schedule running all its earlier slots at once (skybleak333)
 * bug #68034 [Scheduler] Fix losing or repeating runs, and truncating float intervals (nicolas-grekas)
 * bug #68026 [Scheduler] Fix ISO 8601 intervals with days, weeks or months being counted as a fixed number of seconds (skybleak333)
 * bug #68025 [Scheduler] Fix cron triggers without a timezone taking the one of the last run after a restart (skybleak333)
 * bug #68030 [Scheduler] Fix the worker crashing when its lock expired during a long run (skybleak333)

### Security

 * security #cve-2026-134790 [Security] Parse the host of redirect targets like browsers do (nicolas-grekas)
 * security #cve-2026-133753 [Security] Require every attribute to be granted with the unanimous strategy (nicolas-grekas)
 * security #cve-2026-133749 [Security] Run the checkPostAuth() method of user checkers in GuardAuthenticatorHandler::authenticateUserAndHandleSuccess() (nicolas-grekas)
 * bug #68359 [Security][Validator] Review Brazilian Portuguese (pt_BR) translations (andretorresdg)
 * bug #68187 [Security] Fix login throttling of requests that have no client IP (nicolas-grekas)
 * bug #68078 [Security][SecurityBundle] Fix profiles listing the access decisions of previous requests (nicolas-grekas)
 * bug #68008 [Security] Count login attempts before checking their credentials (nicolas-grekas)
 * bug #68010 [Security] Limit login attempts of IPv6 clients by their /64 network (nicolas-grekas)
 * bug #68007 [Security] Keep the IP limit of login throttling on successful logins (nicolas-grekas)
 * bug #67991 [Security] Remove accents and invisible characters from login throttling keys (nicolas-grekas)
 * bug #67845 [Security] Fix the login throttling message announcing one minute too many (lazerg)
 * bug #67875 [Security] Reject X509 DNs whose identifier attribute appears more than once (nicolas-grekas)
 * bug #67876 [Security] Clear the pre-authenticated token when REMOTE_USER is empty (nicolas-grekas)

### SecurityBundle

 * bug #68098 [SecurityBundle] Avoid unintended session usage with remember-me on stateless routes (isihussain)
 * bug #68075 [SecurityBundle] Put the listeners of a lazy firewall context back after tracing them (Amoifr)

### Semaphore

 * bug #68042 [Semaphore] Fix RedisStore expiring semaphores too early (nicolas-grekas)
 * bug #68011 [Semaphore] Fix LockStore::save() trusting slots that were lost on the backend (skybleak333)

### Serializer

 * security #cve-2026-133761 [Serializer] Limit the nesting depth of CSV headers (jack-worman)
 * security #cve-2026-133752 [Serializer] Compute the allowed attributes for the class being denormalized (nicolas-grekas)
 * bug #68389 [Serializer] Handle invalid input types in DateTimeZoneNormalizer (malekkadri)
 * bug #68391 [Serializer] Fix empty CSV line endings (malekkadri)
 * bug #68351 [Serializer] Handle mixed/template array keys and DNF/template types in denormalization (prateekbhujel)
 * bug #68349 [Serializer] Fix PropertyNormalizer with virtual hooked properties and inherited private(set) (prateekbhujel)
 * bug #68348 [Serializer] Respect COLLECT_DENORMALIZATION_ERRORS => false in Serializer::denormalize() (prateekbhujel)
 * bug #68293 [Serializer] Limit the caches that grow with each nesting path (nicolas-grekas)
 * bug #68292 [Serializer] Don't ask PropertyInfo about each case variant of an attribute name (nicolas-grekas)
 * bug #67913 [Serializer] Refuse an object where an array of objects is expected (haraldpdl)
 * bug #67883 [Serializer] Don't read untyped attributes with deep_object_to_populate (nicolas-grekas)
 * bug #67878 [Serializer] Don't call methods named after the attributes being denormalized (nicolas-grekas)
 * bug #67887 [Serializer][Templating] Limit more caches that grow with the input (nicolas-grekas)
 * bug #67888 [Serializer] Limit the caches that grow with unknown keys (nicolas-grekas)
 * bug #67884 [Serializer][Templating] Limit the caches that grow with each input value (nicolas-grekas)
 * bug #67882 [Serializer] Apply ignored attributes to setter and adder aliases (nicolas-grekas)
 * bug #67877 [Serializer] Ignore undeclared property paths with brackets (nicolas-grekas)

### Stopwatch

 * bug #68378 [Stopwatch] Fix incorrect start time for nested event periods (malekkadri)

### String

 * bug #68395 [String] Fix source encoding detection in toByteString() (malekkadri)
 * bug #68375 [String] Fix negative offsets when searching for multiple needles (malekkadri)

### Translation

 * bug #68402 [Translation] Keep "0" message IDs and translations in gettext loaders (malekkadri)
 * bug #68397 [Translation] Handle malformed INI translation resources (malekkadri)
 * bug #68390 [Translation] Handle invalid JSON translation resource types (malekkadri)
 * bug #68387 [Translation] Fix handling of zero catalogue metadata keys and domains (malekkadri)
 * minor #67957 [Translation] Add the license terms of the XML schemas (nicolas-grekas)

### Tui

 * bug #68256 [Tui] Don't cut a select list label that fits (phcorp)
 * bug #68254 [Tui] Show the minimum lines of an editor past its content (phcorp)
 * bug #68255 [Tui] Name the argument of EditorWidget::expandVertically() like its interface (phcorp)
 * bug #68247 [Tui] Turn the background off at the end of a wrapped line (phcorp)
 * bug #68242 [Tui] Turn strikethrough and inverse off at the end of a wrapped line (phcorp)
 * bug #68241 [Tui] Hide HTML comments in Markdown (phcorp)
 * bug #68240 [Tui] Recognize unmodified F1, F2 and F4 sent as CSI P, Q and S (phcorp)
 * bug #68239 [Tui] Restore the terminal when the process exits without stop() (phcorp)
 * bug #68185 [Tui] Let a TUI dropped without being stopped be garbage collected (phcorp)
 * bug #67997 [Tui] Don't leave a style open at the end of a wrapped line (nicolas-grekas)
 * bug #67998 [Tui] Close a hyperlink at the end of a wrapped line and reopen it on the next one (phcorp)
 * bug #67995 [Tui] Don't carry a style that ends where a line wraps over to the next line (phcorp)
 * bug #67893 [Tui] Restore inherited styles after a styled sub-element (nicolas-grekas)
 * bug #67869 [Tui] Keep styled underlines (SGR 4:n) on wrapped lines (phcorp)
 * bug #67868 [Tui] Restore the widget style after a sub-element styled with applyElement() (phcorp)
 * bug #67867 [Tui] Fix the tracked rects of subtrees rendered without position tracking (phcorp)

### TwigBridge

 * bug #68086 [TwigBridge] Remove required class from expanded choice option labels (X-Coder264)

### TypeInfo

 * bug #68199 [TypeInfo] Resolve conditional PHPDoc return types (drewmt)
 * bug #68005 [TypeInfo] Fix `Type::fromValue()` for generators that yield boolean keys (nicolas-grekas)
 * bug #67972 [TypeInfo] Fix `Type::fromValue()` for string keys that name a callable (nicolas-grekas)
 * bug #67965 [TypeInfo] Throw `UnsupportedException` on malformed type strings (nicolas-grekas)
 * bug #67964 [TypeInfo] Fix infinite recursion when a type alias import uses another case for the class name (nicolas-grekas)
 * bug #67974 [TypeInfo] Fix infinite recursion in `Type::fromValue()` with cyclic values (lazerg)
 * bug #67951 [TypeInfo] Fix resolving the PHPDoc types of a class with the imports of its traits (nicolas-grekas)
 * bug #67936 [TypeInfo] Fix resolving the PHPDoc types of trait members (nicolas-grekas)
 * bug #67904 [TypeInfo] Preserve distinct union and intersection members (X-Coder264)
 * minor #67953 [TypeInfo] Cover untagged template inheritance with tests (X-Coder264)

### Validator

 * bug #68386 [Validator] Fix the error of Count when its max is zero (nicolas-grekas)
 * bug #68377 [Validator] Fix incorrect validation error for zero maximum length (malekkadri)
 * bug #68360 [Validator] Fix the Portuguese (pt) translation of the Currency constraint message (andretorresdg)
 * bug #68350 [Validator] Skip write-only virtual properties in Cascade and PropertyInfoLoader (prateekbhujel)
 * bug #68274 [Validator] Fix DateTime constraint throwing ValueError on values containing a null byte (pcbeingused333)
 * bug #68097 [Validator] Fix the IBAN formats sync script and synchronize formats (egbavou)
 * bug #67984 [Validator] Fix IBAN format for Côte d'Ivoire (egbavou)
 * minor #68226 [Validator] Fix the dead Have I Been Pwned API link (farisbasha)

### VarDumper

 * bug #68060 [VarDumper] Don't turn object property names into dump attributes and link only to http(s) URLs (nicolas-grekas)
 * bug #68058 [VarDumper] Escape the content type of images in HtmlDumper (nicolas-grekas)

### WebProfilerBundle

 * bug #68059 [WebProfilerBundle] Ignore debug headers of cross-origin responses and only link to http(s) URLs (nicolas-grekas)

### Workflow

 * bug #68082 [Workflow] Escape backslashes in Graphviz HTML labels (fabpot)

### Yaml

 * bug #68077 [Yaml] Fix anchors, aliases and unsupported entries in flow mapping keys (nicolas-grekas)
 * bug #68069 [Yaml] Keep spaces in plain flow mapping keys (eyupcanakman)
 * bug #68024 [Yaml] Fix block scalars losing their trailing newline after leading comments (eyupcanakman)
 * bug #67881 [Yaml] Don't copy long nested blocks at each nesting level (nicolas-grekas)
 * bug #67880 [Yaml] Bound the number of nodes that collection aliases expand to (nicolas-grekas)

### Other

 * minor #68250 Limit how many suites run at once on the Windows CI of 5.4 (nicolas-grekas)
 * minor #68238 Download CI binaries from symfony-tools/binary-utils (nicolas-grekas)
 * minor #68229 Remove the security-triage skill (nicolas-grekas)
 * minor #68085 Missing translations for Albanian (sq) (isihussain)

## 8.1.11 (2026-11-04)

### AssetMapper

 * bug #67802 [AssetMapper] Fix the resolution of relative paths in downloaded packages (nicolas-grekas)
 * bug #67750 [AssetMapper] Decode the version of a jsDelivr import before resolving it (mathieudz)
 * bug #67621 [AssetMapper] Fix `importmap:remove` deleting the files of local entries (nicolas-grekas)

### BrowserKit

 * bug #67685 [BrowserKit] Match cookies across equivalent IPv6 addresses (X-Coder264)
 * bug #67684 [BrowserKit] Expire cookies dated at the Unix epoch (X-Coder264)

### Cache

 * bug #67759 [Cache] Fix FilesystemTagAwareAdapter::deleteItems() returning true when some items could not be deleted (nicolas-grekas)
 * bug #67741 [Cache] Fix Redis deleteItems() returning true when some items could not be deleted (nicolas-grekas)
 * bug #67736 [Cache] Fix tag-aware deleteItems() returning false when the per-item retry succeeds (nicolas-grekas)
 * bug #67720 [Cache] Retry failed early expiration callbacks (nicolas-grekas)
 * bug #67703 [Cache] Honor the $save flag set by the callback in EarlyExpirationHandler (BenMacha)
 * bug #67714 [Cache] Preserve null results from synchronous early recomputation (nicolas-grekas)
 * bug #67681 [Cache] Add support for relay 0.61 (nicolas-grekas)
 * minor #67744 [Cache] Mark connection options as #[\SensitiveParameter] (nicolas-grekas)

### Config

 * security #ghsa-5jff-8h8q-r5qx [Config] Do not validate XML documents on parse (nicolas-grekas)

### Console

 * bug #67832 [Console] Fix ProgressBar::iterate() keeping the max of a previous iterable for a non-countable one (nicolas-grekas)
 * bug #67831 [Console] Fix ProgressBar's percent after finish() on undecorated output without a max (nicolas-grekas)
 * bug #67830 [Console] Fix ProgressBar::finish() with a lowered max and restarting a finished bar without a max (jack-worman)
 * bug #67823 [Console] Fix ProgressBar frames on undecorated output when resuming, restarting or finishing (jack-worman)
 * bug #67811 [Console] Fix ProgressBar::setMaxSteps() not updating the percentage (nicolas-grekas)
 * bug #67805 [Console] Fix ProgressBar::start() computing the percentage against the previous max (jack-worman)
 * bug #67770 [Console] Fix outline block lines ending with a backslash (nicolas-grekas)
 * bug #67769 [Console] Fix text ending with a backslash escaping the closing tag that follows it (nicolas-grekas)
 * bug #67762 [Console] Keep an escaped tag delimiter with its backslash when wrapping text (initd-it)
 * bug #67677 [Console] Register service argument locators under the resolved names of commands (kbond)
 * bug #67634 [Console] Fix `setRow()`, `setColumnMaxWidth()` and consecutive rowspans in `Table` (nicolas-grekas)
 * bug #67633 [Console] Fix `Table` cells that span rows when they follow a cell that spans columns (ybai08)

### DependencyInjection

 * bug #67757 [DependencyInjection] Fix `#[Target]` resolution when two names give the same camelCase alias (nicolas-grekas)

### Filesystem

 * security #ghsa-6prc-h956-hxjq [Filesystem] Only treat a valid URI scheme as the root of a path (nicolas-grekas)
 * bug #67786 [Filesystem] Fix failure handling in remove() (nicolas-grekas)
 * bug #67778 [Filesystem] Reserve temporary removal directories atomically (X-Coder264)

### Finder

 * bug #67785 [Finder] Fix Glob::toRegex() producing an invalid regex for bracket expressions containing a slash (0xABCD01)

### Form

 * bug #67776 [Form] Map data validation errors to the sibling form that has the field (nicolas-grekas)
 * bug #67772 [Form] Keep validation errors on their originating form (X-Coder264)
 * bug #67699 [Form] Validate the collection entries that keep_as_list doesn't need to renumber (BenMacha)
 * bug #67731 [Form] Fix `allow_delete` removing collection entries submitted as null (nicolas-grekas)
 * bug #67700 [Form] Ignore collection entries with invalid names when allow_add is enabled (BenMacha)
 * bug #67702 [Form] Fix submitting "0" to a non-compound root form (BenMacha)
 * bug #67713 [Form] Skip unsubmitted collection entries with `delete_empty` (nicolas-grekas)
 * bug #67701 [Form] Fix the post_max_size check when it is set to a negative value (BenMacha)
 * bug #67650 [Form] Preserve the Unix epoch in date string transformation (ahbaqdadi)
 * minor #67795 [Form] Review Greek translations (sogav21)
 * minor #67773 [Form] Review Croatian translations (HypeMC)
 * minor #67674 [Form] Review Polish translations (lukaszkrakowiak)
 * minor #67660 [Form] Review Japanese translations (OTA-EITA)
 * minor #67623 [Form][Validator] Review Slovak (sk) translations (tito10047)
 * minor #67642 [Form][Validator] Review and improve Chinese (zh_CN) translations (siganushka)
 * minor #67635 [Form][Validator] Review and fix Luxembourgish (lb) translations (mweimerskirch)
 * minor #67632 [Form] Fix Dutch translations for validators (mdalikadar)
 * minor #67631 [Form] Fix Italian translations for validators (mdalikadar)
 * minor #67626 [Form][Security][Validator] Review Vietnamese translations (HongTin2104)
 * minor #67622 [Form][Validator] review translations for Ukrainian (uk) (qconer)
 * minor #67627 [Form][Validator] Review translations for Chinese (zh_TW) (HsukqiLee)
 * minor #67447 [Form] Review Turkish (tr) validator translations (erenbati)
 * minor #67617 [Form][Validator] Review German translations (Rommmoa)

### HtmlSanitizer

 * security #ghsa-q8jq-xrf4-v5j8 [HtmlSanitizer] Apply the URL policy to srcset and imagesrcset (nicolas-grekas)
 * security #cve-2026-118517 [HtmlSanitizer] Require special schemes and scheme-relative URLs to carry a non-empty authority (nicolas-grekas)
 * security #ghsa-wm2w-4mgj-vw33 [HtmlSanitizer] Fix meta refresh URL sanitization bypass (nicolas-grekas)

### HttpClient

 * security #ghsa-c7hm-wqwp-f9v8 [HttpClient] Pin the IP of cached hosts in NoPrivateNetworkHttpClient (nicolas-grekas)
 * security #ghsa-gq53-v8w2-gjhj [HttpClient] Don't send the options of the default scope to other origins in ScopingHttpClient (nicolas-grekas)
 * bug #67619 [HttpClient] Let PHP destruct the response decorated by TraceableResponse (nicolas-grekas)
 * bug #67612 [HttpClient] Fix AsyncResponse throwing a LogicException when it is canceled while streaming (nicolas-grekas)
 * bug #67610 [HttpClient] Fix getContent() returning a truncated body when the response is canceled while it reads it (nicolas-grekas)
 * bug #67599 [HttpClient] Fix reading a traced CurlResponse as a stream after its decorator is destructed (PhilETaylor)
 * bug #67609 [HttpClient] Fix CurlHttpClient writing the body of a response to stdout when it is canceled during stream() (nicolas-grekas)
 * bug #67605 [HttpClient] Fix clearing the DNS cache of pending requests when a traced response is destructed (nicolas-grekas)

### HttpFoundation

 * security #ghsa-xg2q-4rrq-657q [HttpFoundation] Split the private ranges usable as trusted proxies from the deny list of private subnets (nicolas-grekas)
 * security #ghsa-xg2q-4rrq-657q [HttpFoundation] Add the list of private ranges usable as trusted proxies (nicolas-grekas)
 * security #cve-2026-118514 [HttpFoundation] Match HEAD requests when GET is listed in a MethodRequestMatcher (nicolas-grekas)
 * security #cve-2026-118514 [HttpFoundation] Match HEAD requests when GET is listed in a RequestMatcher (nicolas-grekas)
 * security #ghsa-5mx8-mwrp-5693 [HttpFoundation] Don't let Request::getBaseUrl() start with a host chosen by the client (nicolas-grekas)
 * security #ghsa-3h27-hjv7-fqjx [HttpFoundation] Don't match the script name in Request::getBaseUrl() when it's only the start of a path segment (jack-worman)
 * bug #67829 [HttpFoundation] Fix Request::getBaseUrl() for a percent-encoded or wrong-case script name after a prefix, and behind an alias (jack-worman)
 * bug #67826 [HttpFoundation] Don't use the script name as Request::getBaseUrl() when it's not in the URI path (jack-worman)
 * bug #67804 [HttpFoundation] Don't match the script name in Request::getBaseUrl() when it's only the start of a path segment (jack-worman)
 * bug #67814 [HttpFoundation] Fix UrlHelper for fragments behind a trusted X-Forwarded-Prefix and for an empty path (nicolas-grekas)
 * bug #67800 [HttpFoundation] Preserve the base URL for query and fragment references (ahbaqdadi)
 * minor #67760 [HttpFoundation][Lock][Semaphore] Do not expose the DSN in the exception thrown for unsupported connections (nicolas-grekas)
 * minor #67746 [HttpFoundation] Mark the DSN and options of SessionHandlerFactory as #[\SensitiveParameter] (nicolas-grekas)

### HttpKernel

 * security #ghsa-hwfg-qwvh-2wfx [HttpKernel] Don't decode CSV and YAML payloads unless `acceptFormat` lists them (nicolas-grekas)
 * security #ghsa-wg5q-m2ww-f3c9 [HttpKernel] Restore the router context of the parent request after a sub-request (nicolas-grekas)
 * bug #67834 [HttpKernel] Accept only form, JSON and XML payloads in `#[MapRequestPayload]` unless `acceptFormat` lists other formats (nicolas-grekas)
 * bug #67683 [HttpKernel] Compute #[Cache] durations without daylight saving time (nicolas-grekas)
 * bug #67607 [HttpKernel] Fix searching profiles by status code 0 (chr-hertel)

### JsonPath

 * security #ghsa-cpww-5vpx-72x7 [JsonPath] Evaluate absolute queries in filters once per query instead of once per node (nicolas-grekas)
 * security #ghsa-cpww-5vpx-72x7 [JsonPath] Parse filter expressions once per query instead of once per node (nicolas-grekas)
 * security #ghsa-cpww-5vpx-72x7 [JsonPath] Bound the regex work of one find() call (nicolas-grekas)
 * bug #67601 [JsonPath] Fix negative-step slices and reject invalid slices on objects (nicolas-grekas)
 * bug #67595 [JsonPath] Fix open-ended slices in the path builder (shuvroroy)

### Lock

 * bug #67748 [Lock] Fix DynamoDbStore listing the values of unknown options instead of their names (nicolas-grekas)
 * minor #67747 [Lock] Mark the options of DynamoDbStore as #[\SensitiveParameter] (nicolas-grekas)
 * minor #67745 [Lock] Mark the DSNs and options of the DBAL and MongoDB stores as #[\SensitiveParameter] (nicolas-grekas)

### Messenger

 * bug #67799 [Messenger] Fix infinite retries when a serializer throws a decoding failure (Ptraaah, nicolas-grekas)
 * bug #67792 [Messenger] Don't reuse a serialized body after replacing the message (dalerazimov)
 * bug #67767 [Messenger] Fix the Redis transport throwing "Redis server went away" when connecting fails (nicolas-grekas)
 * bug #67753 [Messenger] Treat Beanstalkd jobs that aren't Messenger envelopes as decoding failures (nicolas-grekas)
 * bug #67719 [Messenger] Track keepalives independently for each received envelope (nicolas-grekas)
 * bug #67712 [Messenger] Stop keeping alive the messages that a listener prevents the worker from handling (BenMacha)
 * bug #67724 [Messenger] Fix Redis DSN credential decoding and exception traces (nicolas-grekas)
 * bug #67711 [Messenger] Do not resend the stamp headers of a received AMQP message (BenMacha)
 * bug #67709 [Messenger] Restore the schema assets filter when the Doctrine transport setup fails (BenMacha)
 * bug #67710 [Messenger] Do not expose the Redis DSN in the invalid host query parameter exception (BenMacha)
 * bug #67654 [Messenger] Wait for all batch handlers before acknowledging a message (andreybolonin)
 * bug #67655 [Messenger] Retry the messages whose batch was flushed during a failed dispatch (nicolas-grekas)
 * bug #67651 [Messenger] Let the worker flush the batches that contain a failed message (nicolas-grekas)
 * bug #67647 [Messenger] Don't hide handler failures when a batch handler acks the same message (nicolas-grekas)
 * bug #67643 [Messenger] Preserve handled stamps when a batch handler nacks (dalerazimov)
 * minor #67771 [Messenger] Do not expose the DSN in the exception thrown when no transport supports it (nicolas-grekas)
 * minor #67763 [Messenger] Treat encoded envelopes whose body or type isn't a string as decoding failures (nicolas-grekas)
 * minor #67766 [Messenger] Ignore the "X-Symfony-Messenger" attribute of an SQS message when it isn't a JSON object (nicolas-grekas)
 * minor #67764 [Messenger] Treat a body or header that isn't a string as a decoding failure in SigningSerializer (nicolas-grekas)
 * minor #67754 [Messenger] Treat Redis stream entries that aren't Messenger envelopes as decoding failures (nicolas-grekas)
 * minor #67739 [Messenger] Mark transport options as #[\SensitiveParameter] (nicolas-grekas)
 * minor #67722 [Messenger] Ignore ids that are not integers when finding a message of the Doctrine transport (BenMacha)
 * minor #67657 [Messenger] Release handled envelopes without waiting for the garbage collector (nicolas-grekas)

### Notifier

 * minor #67761 [Notifier][Translation] Do not expose the DSN in the exception thrown when its password is missing (nicolas-grekas)

### ObjectMapper

 * bug #67820 [ObjectMapper] Skip readonly and asymmetric visibility target properties without a property accessor (nicolas-grekas)

### PropertyAccess

 * bug #67733 [PropertyAccess] Fix parsing type errors thrown by anonymous classes (nicolas-grekas)
 * bug #67682 [PropertyAccess] Handle uninitialized properties of anonymous classes on PHP 8.6 (nicolas-grekas)

### PropertyInfo

 * bug #67788 [PropertyInfo] Don't turn intersection types into class names in PhpDocExtractor (nicolas-grekas)
 * bug #67789 [PropertyInfo] Return `null` for docblock types the extractors can't resolve (nicolas-grekas)

### RateLimiter

 * bug #67705 [RateLimiter] Validate the refill amount, the fixed window interval and the sliding window limit (BenMacha)
 * bug #67603 [RateLimiter] Apply a changed limit to stored calendar-aligned windows (nicolas-grekas)
 * bug #67598 [RateLimiter] Preserve calendar-aligned reservations across periods (shuvroroy)

### Routing

 * security #cve-2026-118516 [Routing] Prevent host placeholders from matching the path in compiled matchers (nicolas-grekas)

### Runtime

 * bug #67679 [Runtime] Terminate the kernel within the FrankenPHP request callback (pokorny344)

### Security

 * security #cve-2026-118513 [Security] Parse the DN into RDNs before extracting the user identifier (nicolas-grekas)
 * security #ghsa-8f57-m8wj-x65w [Security] Run checkPostAuth() of user checkers on programmatic logins (nicolas-grekas)
 * minor #67738 [Security] Fix `Voter` with anonymous classes and nested `supports()` calls (nicolas-grekas)
 * minor #67707 [Security] Reject login links with an out of range "expires" parameter (BenMacha)
 * minor #67708 [Security] Ignore target and failure paths that are neither paths nor absolute URLs (BenMacha)
 * minor #67716 [Security] Reject malformed login link user identifiers (nicolas-grekas)
 * minor #67706 [Security] Reject remember-me cookies with an invalid expiration time (BenMacha)

### Serializer

 * security #ghsa-hqp2-7rr8-hf26 [Serializer] Ignore undeclared property paths when denormalizing (nicolas-grekas)
 * security #cve-2026-118515 [Serializer] Don't build UploadedFile and other file objects from denormalized data (nicolas-grekas)
 * security #ghsa-pxj9-jh84-vhm5 [Serializer] Lowercase the scheme of data URIs before opening them (nicolas-grekas)
 * bug #67752 [Serializer] Skip empty lines when decoding multi-column CSV documents (0xABCD01)
 * bug #67665 [Serializer] Fix denormalizing a data URI ending with slashes to a File (ahmed-bhs)

### Translation

 * bug #67669 [Translation] Don't read provider responses as file paths (nicolas-grekas)
 * minor #67625 [Translation] Reviewed the Danish translation in issue #65554 (mcardle)

### Tui

 * bug #67809 [Tui] Fix ProgressBarWidget when changing the max and with negative values (nicolas-grekas)

### TypeInfo

 * bug #67793 [TypeInfo] Fix resolving unions and intersections that PHPStan accepts (paulferrett, nicolas-grekas)
 * bug #67782 [TypeInfo] Leave out type aliases that cannot be resolved (paulferrett)

### Validator

 * security #ghsa-4qpf-57w4-m3wc [Validator] Reject non-public IP addresses in the no-priv, no-res and only-public modes (nicolas-grekas)
 * bug #67787 [Validator] Only extract property types when auto-mapping applies (paulferrett)
 * minor #67644 [Validator] Show the count in the word count messages of locales with a single plural form (nicolas-grekas)

### WebProfilerBundle

 * bug #67618 [WebProfilerBundle] Reset the CSP handler between requests (norkunas)
 * bug #67620 [WebProfilerBundle] Reset the profiler Twig extension between requests (nicolas-grekas)
 * bug #67606 [WebProfilerBundle] Return a 404 when opening the profiler file viewer without a file (kevinsleegerslameco, nicolas-grekas)

### Yaml

 * security #ghsa-hwfg-qwvh-2wfx [Yaml] Fix exponential and quadratic parse times (nicolas-grekas)
 * security #ghsa-hwfg-qwvh-2wfx [Yaml] Fix quadratic parse times (nicolas-grekas)
 * bug #67735 [Yaml] Strip the byte order mark at the start of a stream (0xABCD01)

### Other

 * bug #67614 Reject trailing newlines in Content-Disposition fallbacks (ahbaqdadi)
 * minor #67675 translation: checked proposed serbian translations (Trysha-rbrn)
 * minor #67676 review(translation): [#64516] reviewed and updated the translation (mikocevar)
 * minor #67695 Allow symfony/mercure-bundle ^0.5 (DavidPrevot)
 * minor #67649 Review translations for Estonian (et) (erkia)

## 8.1.10 (2026-10-28)

### AssetMapper

 * bug #67240 [AssetMapper] Fix `importmap:update` and `importmap:remove` deleting vendor files when they fail (nicolas-grekas)

### BrowserKit

 * bug #67235 [BrowserKit] Send a Content-Length header when uploading files (nicolas-grekas)
 * bug #67104 [BrowserKit] Fix HttpBrowser ignoring UploadedFile instances (nicolas-grekas)
 * bug #67102 [BrowserKit] Fix URI resolution for mixed-case schemes and base URIs without path (nicolas-grekas)

### Cache

 * bug #67574 [Cache] Fix items losing their tags when saved after a concurrent invalidation (nicolas-grekas)
 * bug #67412 [Cache] Fix Relay Cluster node selection when clearing pools (nicolas-grekas)
 * bug #67036 [Cache] Detect ElastiCache Serverless eviction policy (nicolas-grekas)
 * bug #67027 [Cache] Fix overriding the adapter of a cache pool that has a provider (nicolas-grekas)
 * bug #66991 [Cache] Fix RedisTagAwareAdapter returning invalidated items from Relay's memory (nicolas-grekas)
 * bug #66978 [Cache] Fix PhpArrayAdapter::warmUp() when another process creates the cache directory (nicolas-grekas)
 * bug #66948 [Cache][HttpKernel] Fix missing #[Cache] headers on 304 responses (nicolas-grekas)

### Config

 * bug #67242 [Config] Quote the default values of arrays in the YAML reference (nicolas-grekas)

### Console

 * bug #67575 [Console] Fix raw token stripping when an option value matches the command (ahbaqdadi)
 * bug #67576 [Console] Don't format escaped tags again when sections measure their lines (nicolas-grekas)
 * bug #67542 [Console] Fix style names with uppercase letters not being applied (wfatih)
 * bug #67533 [Console] Fix `Table` header cells that span rows and escaped tags in `TableCell` (nicolas-grekas)
 * bug #67523 [Console] Fix the alignment of wrapped `Table` cells and newlines around style tags (nicolas-grekas)
 * bug #67522 [Console] Fix styles that leak out of `Table` cells (nicolas-grekas)
 * bug #67507 [Console] Fix `Helper::removeDecoration()` keeping escaped `>` and trailing backslashes (nicolas-grekas)
 * bug #67386 [Console] Preserve temporary input files in forked processes (nicolas-grekas)
 * bug #67373 [Console] Fix shell completion when a global option conflicts with an option of _complete (lyrixx)
 * bug #67329 [Console] Fix StringInput dropping quotes inside a quoted option value (mkantautas)
 * bug #67208 [Console] Support sections in TestOutput (norkunas)
 * bug #67161 [Console] Fix invalid null device redirection on Windows (laloona)
 * bug #67146 [Console] Fix locking a command again after acquiring its lock failed (nicolas-grekas)
 * bug #67147 [Console] Lock an invokable command on the name of the command that runs it (nicolas-grekas)
 * bug #67144 [Console] Stop a failed release from wedging the lock of a command (HypeMC)
 * bug #67143 [Console] Lock an invokable command on its name alone, not on its aliases (HypeMC)
 * bug #67132 [Console] Fix markdown tables with colspan cells or several header rows (nicolas-grekas)
 * bug #67128 [Console] Always write a valid header and delimiter row in markdown tables (ybai08)
 * bug #67092 [Console] Only rewrite the changed lines when appending a table row (semx)
 * bug #67111 [Console] Fix several bugs when sections count the rows of their lines (nicolas-grekas)
 * bug #67099 [Console] Fix clearing section lines that are wider than the terminal (nicolas-grekas)
 * bug #67088 [Console] Fix hyperlinks next to a literal `<` or `>` (nicolas-grekas)
 * bug #67039 [Console] Preserve ANSI sequences when wrapping output (nicolas-grekas)
 * bug #66981 [Console] Fix two state bugs in OutputFormatterStyle (nicolas-grekas)
 * bug #66971 [Console] Fix how sections count and redraw their lines (nicolas-grekas)
 * bug #66942 [Console] Escape pipes and newlines in markdown tables (lazerg)
 * bug #66943 [Console] Fix nested applications exiting on signals handled by the outer application (nicolas-grekas)
 * minor #67482 [Console][SecurityBundle] Fix two tests that fail on every 5.4 pull request (nicolas-grekas)

### CssSelector

 * bug #67119 [CssSelector] Fix more bugs in the translation to XPath (nicolas-grekas)
 * bug #67097 [CssSelector] Fix :is() and :where() ignoring combinators and structural pseudo-classes (nicolas-grekas)
 * bug #67098 [CssSelector] Fix :has() matching the element itself and ignoring structural pseudo-classes (nicolas-grekas)
 * bug #67096 [CssSelector] Fix several bugs in the translation to XPath (nicolas-grekas)

### DependencyInjection

 * bug #67376 [DependencyInjection] Preserve XML schema temporary files in forked processes (mbeccati)
 * bug #67300 [DependencyInjection] Fix lazy closures for static and never-returning methods (nicolas-grekas)
 * bug #67269 [DependencyInjection] Fix `process()` running twice on extensions also registered as compiler passes (HypeMC)
 * bug #67241 [DependencyInjection] Fix autowiring intersection types with aliases of aliases (nicolas-grekas)
 * bug #67239 [DependencyInjection] Fix env vars reported as never used when overriding an extension service (nicolas-grekas)
 * bug #67134 [DependencyInjection] Keep lazy closures lazy when their service is part of a circular reference (nicolas-grekas)
 * bug #67117 [DependencyInjection] Fix `#[AutowireServiceClosure]` ignoring `#[Target]` (nicolas-grekas)
 * bug #67079 [DependencyInjection] Fix the proxy tags of lazy arguments typed as a nullable intersection (nicolas-grekas)
 * bug #67078 [DependencyInjection] Fix lazy nullable arguments whose service is missing (nicolas-grekas)
 * bug #67053 [DependencyInjection] Allow `#[Lazy]` with an interface on union types (HypeMC)
 * bug #67017 [DependencyInjection] Release the closures that reference the container when resetting it (nicolas-grekas)
 * bug #67009 [DependencyInjection] Don't initialize lazy services when resetting the container (nicolas-grekas)
 * minor #67221 [DependencyInjection][VarDumper] Import the PHPUnit attributes that some tests use without a use statement (nicolas-grekas)

### Doctrine

 * minor #67056 [Doctrine][Messenger] Handle disabled `pcntl_signal_dispatch` when receiving messages (aragon999)

### DoctrineBridge

 * bug #67116 [DoctrineBridge] Fix dispatching events after a lazy listener failed to initialize (nicolas-grekas)
 * bug #67029 [DoctrineBridge] Collect queries executed during request termination (nicolas-grekas)

### DomCrawler

 * bug #67443 [DomCrawler] Drop the base fragment when resolving an empty URI (wleeaf)
 * bug #67440 [DomCrawler] Resolve `0` as a relative URI (nicolas-grekas)
 * bug #67438 [DomCrawler] Fix dot segment handling in UriResolver (wleeaf)
 * bug #67396 [DomCrawler] Exclude script text from option values (nicolas-grekas)
 * bug #67397 [DomCrawler] Fix select defaults and disabled options with duplicate values (nicolas-grekas)
 * bug #67395 [DomCrawler] Do not submit fields inside a disabled fieldset (randomsymbols)
 * bug #67394 [DomCrawler] Skip disabled options when choosing the default value of a select (randomsymbols)
 * bug #67392 [DomCrawler] Do not submit reset inputs (randomsymbols)
 * bug #67393 [DomCrawler] Strip and collapse whitespace in option text used as value (randomsymbols)
 * bug #67385 [DomCrawler][HttpKernel][Process][Translation] Fix cleanup after forking (nicolas-grekas)
 * bug #67200 [DomCrawler] Ignore documents without a root element in addNode() (nicolas-grekas)
 * bug #67035 [DomCrawler] Remove temporary uploads at shutdown (nicolas-grekas)

### ErrorHandler

 * bug #67238 [ErrorHandler] Fix DebugClassLoader suggesting template types as native return types (nicolas-grekas)
 * bug #67236 [ErrorHandler] Log uncaught exceptions like PHP does when no logger is set (nicolas-grekas)

### ExpressionLanguage

 * security #cve-2026-109449 [ExpressionLanguage] Bound the nesting level of parsed expressions (nicolas-grekas, lazerg)

### Finder

 * bug #67157 [Finder] Match symlinks against their own path in ignoreVCSIgnored() (nicolas-grekas)
 * bug #67152 [Finder] Respect `.git/info/exclude` in `ignoreVCSIgnored()` (ephpicman)
 * bug #67113 [Finder] Fix `followLinks()` looping on circular symlinks (nicolas-grekas)
 * bug #67109 [Finder] Fix negated bracket expressions in gitignore patterns (nicolas-grekas)
 * bug #67094 [Finder] Treat unclosed brackets and braces in glob patterns as literal characters (nicolas-grekas)
 * bug #67026 [Finder] Only treat patterns that compile as regexps (nicolas-grekas)
 * bug #67075 [Finder] Fix wildcards and escapes inside glob bracket expressions (nicolas-grekas)
 * bug #67074 [Finder] Fix backslash escapes in gitignore patterns (nicolas-grekas)
 * bug #67066 [Finder] Fix escaped brackets in glob patterns (wfatih)

### Form

 * bug #67495 [Form] Fix `delete_empty` with object collections (nicolas-grekas)
 * bug #67410 [Form] Reject week numbers lower than 1 in WeekToArrayTransformer (wfatih)
 * bug #67101 [Form] Invalidate cached resources when a block hierarchy changes (drewmt)
 * bug #67110 [Form] Fix where `collection_entry` is inserted in the block prefixes of a collection prototype (nicolas-grekas)
 * bug #67007 [Form] Fix `debug:form` for types calling `addNormalizer()`, `setDeprecated()`, `setInfo()` or `getInfo()` on inherited options (andyexeter)
 * bug #67010 [Form] Fix `debug:form` listing an overridden option twice (nicolas-grekas)
 * bug #66958 [Form] Fix rendering the parent block twice from a form theme block (nicolas-grekas)
 * bug #66956 [Form] Clear the renderer state when rendering a block fails (KevinMartinsDev)
 * minor #67589 [Form] Refine Persian date interval and locale translations (ephpicman)
 * minor #67566 [Form] Improve Persian validator translations (ephpicman)
 * minor #67546 [Form] Review Indonesian validator translations (Yoruxyv)
 * minor #67531 [Form] Review Arabic translations (MohannadElemary)
 * minor #67519 [Form] Review Swedish translations (JakobHallin)
 * minor #67517 [Form][Validator] Review Latvian translations (k0d3r1s)
 * minor #67498 [Form] Review pt_BR translations (anderson-oliveira-git)
 * minor #67502 [Form] Remove needs-review-translation state from Spanish translations (abp002)
 * minor #67449 [Form][Security][Validator] Add Central Kurdish (ckb) translations (RawanD201)
 * minor #67441 [Form][Security][Validator] Review Thai translations (Warayuth014)
 * minor #67437 [Form] Review Russian translations (lazerg)
 * minor #67330 [Form] Change the validator translations to use neutral messages. (Fan2Shrek)
 * minor #67354 [Form][Security][Validator] Correct Arabic translations (malekkadri)

### FrameworkBundle

 * bug #67516 [FrameworkBundle] Make secrets key generation and list updates safe to interrupt (nicolas-grekas)
 * bug #67511 [FrameworkBundle] Make secrets key rotation safe to interrupt (cestercian)
 * bug #67494 [FrameworkBundle][Serializer] Fix autowired normalizers being shared between named serializers (nicolas-grekas)
 * bug #67288 [FrameworkBundle] Fix `TestContainer::initialized()` for private services (nicolas-grekas)
 * bug #60091 [FrameworkBundle][Serializer] Fix nested normalizers being shared between named serializers (HypeMC)
 * bug #67245 [FrameworkBundle] Fix describing classes whose docblock only has a tag (nicolas-grekas)
 * bug #67179 [FrameworkBundle][HttpKernel] Collect garbage cycles in the callers of `Kernel::shutdown()` (nicolas-grekas)
 * bug #66989 [FrameworkBundle] Reset the whole request context, not only its parameters (nicolas-grekas)
 * bug #66944 [FrameworkBundle] Fix request context parameters leaking between requests (nicolas-grekas)

### HtmlSanitizer

 * bug #67227 [HtmlSanitizer] Don't cut a multibyte character when truncating the input to its maximum length (nicolas-grekas)
 * bug #67226 [HtmlSanitizer] Ignore meta charset declarations in NativeParser (lazerg)

### HttpClient

 * bug #67513 [HttpClient] Fix retry delays longer than the idle timeout (nicolas-grekas)
 * bug #67223 [HttpClient] Fix NativeHttpClient sending paused requests up to one second late (nicolas-grekas)
 * bug #67112 [HttpClient] Fix `AmpHttpClient` reporting completed responses up to one second late (nicolas-grekas)
 * bug #67052 [HttpClient] Fix CurlHttpClient leaking temp file streams (bakugo)
 * bug #67085 [HttpClient] Fix CurlHttpClient leaking the curl handle of responses closed while performing (nicolas-grekas)
 * bug #66940 [HttpClient] Ignore negative `CURLOPT_MAXREDIRS` values in `GuzzleHttpHandler` (nicolas-grekas)
 * bug #66938 [HttpClient] Don't add the `query` option again to redirect targets in `NoPrivateNetworkHttpClient` (nicolas-grekas)

### HttpFoundation

 * security #cve-2026-108082 [HttpFoundation] Remove the ambiguity that makes HeaderUtils::split() backtrack (nicolas-grekas)
 * bug #67504 [HttpFoundation] Ignore malformed and multiple ranges in BinaryFileResponse (jack-worman)
 * bug #67501 [HttpFoundation] Don't reject suffix ranges longer than the file in BinaryFileResponse (jack-worman)
 * bug #67496 [HttpFoundation] Match whole subtags in `Request::getPreferredLanguage()` (nicolas-grekas)
 * bug #67296 [HttpFoundation] Handle filter failures in array values (nicolas-grekas)
 * bug #67345 [HttpFoundation] Fix cookie names and header parsing (nicolas-grekas)
 * bug #67126 [HttpFoundation] Fix MigratingSessionHandler sending needless cookies to delete empty sessions (nicolas-grekas)
 * bug #67123 [HttpFoundation] Destroy empty sessions in updateTimestamp() of the Redis, Memcached, MongoDb and Pdo session handlers (PhilETaylor)
 * bug #67125 [HttpFoundation] Don't marshall empty session data in MarshallingSessionHandler (nicolas-grekas)
 * bug #67059 [HttpFoundation] Don't announce a Content-Length on non-successful BinaryFileResponse (lazerg)
 * bug #67060 [HttpFoundation] Register the session shutdown function only once in NativeSessionStorage (lazerg)

### HttpKernel

 * bug #67581 [HttpKernel] Don't keep the stale container when rebuilding it fails (lazerg)
 * bug #67461 [HttpKernel] Don't put the HTTP method in the default key of #[RateLimit] (nicolas-grekas)
 * bug #67158 [HttpKernel] Replace the error handler loggers installed by a previous container (nicolas-grekas)
 * bug #67120 [HttpKernel] Fix transient failures in ResponseCacheStrategyTest (nicolas-grekas)
 * bug #67114 [HttpKernel] Fix `ExceptionEvent::isKernelTerminating()` for exceptions thrown by terminate listeners (nicolas-grekas)
 * bug #67083 [HttpKernel] Make `Kernel::terminate()` go through `http_cache` like `handle()` does (nicolas-grekas)
 * bug #66997 [HttpKernel] Fix FileProfilerStorage not removing some expired profiles (nicolas-grekas)
 * bug #66992 [HttpKernel] Don't list expired profiles in the profiler search (javiereguiluz)
 * bug #66922 [HttpKernel] Reset the default logger between requests (KevinMartinsDev)
 * minor #66967 [HttpKernel] Document registering after -10000 when the new controller has other parameters (Florian-B)
 * minor #66946 [HttpKernel] Document how to keep controller attributes when replacing the controller (nicolas-grekas)

### Intl

 * bug #67543 [Intl] Fix Timezones::getRawOffset() depending on the default timezone around DST transitions (wfatih)
 * bug #67485 [Intl] Add the locales that have a three-letter language code (nicolas-grekas)
 * bug #67476 [Intl] Fix EmojiTransliterator on empty slices and on slices that split a surrogate pair (nicolas-grekas)
 * minor #67509 [Intl] Update the ICU data to 79.1 (nicolas-grekas)

### JsonStreamer

 * bug #67587 [JsonStreamer] Reject scalar values of the wrong type instead of converting them (nicolas-grekas)
 * bug #67515 [JsonStreamer] Fix explicit `null` handling in the string reader and reject it on non-nullable types (mtarld)
 * bug #67467 [JsonStreamer] Ignore static properties when reading and writing objects (nicolas-grekas)
 * bug #67466 [JsonStreamer] Stop ignoring properties set to the internal missing value marker (nicolas-grekas)
 * bug #67415 [JsonStreamer] Fix numeric streamed names (mtarld)
 * bug #67381 [JsonStreamer] Fix string validation and non-seekable stream reads (nicolas-grekas)
 * bug #67351 [JsonStreamer] Fix exponential data model on unions of already generated classes (mtarld)
 * bug #67339 [JsonStreamer] Fix value transformers called on missing properties (mtarld)
 * bug #67349 [JsonStreamer] Fix reading JSON lists as non-list arrays from streams (mtarld)
 * minor #67370 [JsonStreamer] Preserve JSON encoding error messages (nicolas-grekas)

### Lock

 * bug #67401 [Lock] Fix database names parsed from MongoDB URIs (nicolas-grekas)

### Mailer

 * bug #67264 [Mailer] Throw a TransportException when proc_open() is not available (Amoifr)
 * bug #67023 [Mailer] Accept Brevo marketing webhook payloads (nicolas-grekas)

### Messenger

 * bug #67556 [Messenger] Reject non-integer fetch sizes (ahbaqdadi)
 * bug #67456 [Messenger] Fix describing classes whose docblock only has a tag in `debug:messenger` (nicolas-grekas)
 * bug #67362 [Messenger] Release deduplication lock after failed dispatch (dalerazimov)
 * bug #67231 [Messenger] Fix the `user_id`, `CC` and `expiration` of republished or delayed AMQP messages (nicolas-grekas)
 * bug #67230 [Messenger] Do not inherit AMQP expiration when sending to another transport (dalerazimov)
 * bug #67150 [Messenger] Never reuse the received AMQP routing key when sending to another transport (dalerazimov)
 * bug #67121 [Messenger] Fix messages retried through Amazon SQS collecting one `TransportMessageIdStamp` per delivery (nicolas-grekas)
 * bug #67115 [Messenger][WebProfilerBundle] Fix tracing messages dispatched from internal functions (nicolas-grekas)
 * bug #67038 [Messenger] Acknowledge messages sent for retry (nicolas-grekas)
 * bug #67084 [Messenger] Fix the in-memory transport decoding the whole queue on each get() (javiereguiluz)
 * bug #67002 [Messenger] Fix the Redis transport after a lost connection (nicolas-grekas)
 * bug #67001 [Messenger] Fix the Amazon SQS connection losing buffered messages when a receive fails (nicolas-grekas)
 * bug #67000 [Messenger] Fix the Amazon SQS connection rethrowing the same error after a failed receive (nicolas-grekas)
 * bug #66973 [Messenger] Fix the Doctrine transport not retrying ack() and reject() on deadlocks (nicolas-grekas)
 * bug #66974 [Messenger] Fix PostgreSqlConnection throwing from its destructor when the database is gone (nicolas-grekas)
 * bug #66975 [Messenger] Fix the worker looping without sleeping just before its time limit (nicolas-grekas)
 * bug #66955 [Messenger] Fix the Beanstalkd transport using the "default" tube after a failed reconnect (nicolas-grekas)
 * bug #66935 [Messenger] Fix DispatchAfterCurrentBusMiddleware staying in a root dispatch after an \Error (KevinMartinsDev)
 * bug #66914 [Messenger] Prevent losing delayed Redis messages on migration failure (dalerazimov)
 * minor #67582 [Messenger] Allow installing the Redis bridge with only ext-relay (lazerg)
 * minor #67072 [Messenger] Fix the Amazon SQS and Beanstalkd transports when `pcntl_signal_dispatch()` is disabled (nicolas-grekas)

### Mime

 * security #cve-2026-45070 [Mime] Reject parameter names containing non-token characters (alexandre-daubois)
 * bug #67497 [Mime] Fix unserializing subclasses of TextPart, DataPart and SMimePart that implement __sleep() (nicolas-grekas)
 * bug #67493 [Mime] Reject non-string values when unserializing TextPart, SMimePart and Email (nicolas-grekas)
 * bug #67472 [Mime] Fix unserializing DataPart payloads created by 6.4 and reject non-string values (nicolas-grekas)
 * bug #67471 [Mime] Fix losing the content of multipart and custom parts when serializing them (nicolas-grekas)
 * bug #67478 [Mime] Escape backslashes in Address::getEncodedName() (munzzyy)
 * bug #67444 [Mime] Escape quotes and backslashes in quoted parameter values (wleeaf)

### MonologBridge

 * bug #67248 [MonologBridge] Fix NotifierHandler not raising levels below Error with Monolog 3 (nicolas-grekas)

### Notifier

 * bug #67307 [Notifier] Fix Transport::fromDsn() when some bridges are installed (javiereguiluz)
 * bug #66998 [Notifier][Sevenio] Fix response code 101 being reported as a success (nicolas-grekas)
 * minor #67261 [Notifier][Brevo] Update the Brevo API documentation link (lbonnet-gda)

### ObjectMapper

 * bug #67268 [ObjectMapper] Remove ``@internal`` from `Mapping` (nikophil)
 * bug #67142 [ObjectMapper] Fix losing the value mapped to a promoted property when a later #[Map] is skipped (nicolas-grekas)
 * bug #67049 [ObjectMapper] Fix the reverse class map overriding source property transforms and dropping property paths (lazerg)
 * bug #67063 [ObjectMapper] Fix the metadata of a property leaking into a class whose name continues the class name (javiereguiluz)

### OptionsResolver

 * bug #67069 [OptionsResolver] Ensure remove() also unsets nested options (wfatih)

### PhpUnitBridge

 * bug #67033 [PhpUnitBridge] Honor --stderr for listener output (nicolas-grekas)

### PropertyAccess

 * bug #67512 [PropertyAccess] Fix writing `SimpleXMLElement` children and dynamic properties of `#[AllowDynamicProperties]` classes (nicolas-grekas)
 * bug #66965 [PropertyAccess] Fix using custom PropertyPathInterface implementations on objects (nicolas-grekas)
 * bug #66932 [PropertyAccess] Fix using custom PropertyPathInterface implementations (HawkForge)

### PropertyInfo

 * bug #67249 [PropertyInfo] Fix resolution of `self`, `static` and `parent` with TypeInfo (nicolas-grekas)
 * bug #67234 [PropertyInfo] Fix resolution of `self`, `static` and `parent` in collection types (nicolas-grekas)

### RateLimiter

 * bug #67204 [RateLimiter] Fix early retry and expiry times, and three consume() edge cases (nicolas-grekas)
 * bug #67203 [RateLimiter] Fix SlidingWindow wait duration when refused by the hits of the current window (florentdestremau)
 * bug #67087 [RateLimiter] Apply updated configuration to stored fixed windows (nicolas-grekas)
 * bug #67022 [RateLimiter] Apply updated configuration to stored token buckets (nicolas-grekas)
 * bug #67021 [RateLimiter] Reject refill intervals below one second (nicolas-grekas)

### Routing

 * bug #67508 [Routing] Don't ignore route conditions that are "0" (nicolas-grekas)
 * bug #67337 [Routing] Remove the "deprecated" key from route definitions in routing.schema.json (momito69)
 * bug #67093 [Routing] Fix HEAD-only routes with UrlMatcher and scheme redirections when both trailing slash variants exist (nicolas-grekas)

### Runtime

 * bug #67174 [Runtime] Don't terminate the last request twice when a FrankenPHP worker stops (nicolas-grekas)

### Scheduler

 * bug #67503 [Scheduler] Fix skipping a run when the cache loses the checkpoint of a running worker (nicolas-grekas)

### Security

 * bug #67560 [Security] Stop logging router errors when a check path does not match the request (nicolas-grekas)
 * bug #67145 [Security][SecurityBundle] Decide the checks of an expression for the token being voted on (Neirda24)
 * bug #67148 [Security] Fix TraceableAccessDecisionManager reusing a finished access decision (nicolas-grekas)
 * bug #67080 [Security] Fix `use_referer` redirecting to the check path (nicolas-grekas)

### SecurityBundle

 * minor #67551 [SecurityBundle] Stop asserting an empty body for the 401 of a rejected access token (nicolas-grekas)

### Serializer

 * bug #67459 [Serializer] Escape formulas in the header row of CSV files (nicolas-grekas)
 * bug #67243 [Serializer] Fix denormalizing a scalar into a union with an object type (nicolas-grekas)
 * bug #67232 [Serializer] Fix normalizing a file that `DataUriNormalizer` denormalized (nicolas-grekas)
 * bug #67139 [Serializer] Fix denormalizing string-keyed collections and unions from XML (nicolas-grekas)
 * bug #67138 [Serializer] Fix denormalizing nested scalar collections from XML (chr-hertel)
 * bug #67055 [Serializer] Fix the first normalized object deciding whether property paths are normalized (HypeMC)
 * bug #67034 [Serializer] Apply ignored attributes to setter and adder aliases (nicolas-grekas)
 * bug #66986 [Serializer] Fix normalizing discriminated classes that have no properties (nicolas-grekas)

### String

 * bug #67361 [String] Fix hyphenated locales in AsciiSlugger (malekkadri)
 * bug #67380 [String] Fix slugger cache changing parent locale transliteration (nicolas-grekas)
 * bug #67284 [String] Preserve text after emoji joiners in width calculations (nicolas-grekas)
 * bug #67068 [String] Fix trim(), trimStart() and trimEnd() with empty chars on unicode strings (wfatih)
 * bug #67091 [String] Fix trim(), trimStart() and trimEnd() with ".." ranges on unicode strings (nicolas-grekas)
 * bug #66994 [String] Fix slice(), splice() and chunk() with very large offsets or lengths (nicolas-grekas)
 * bug #66969 [String] Fix UnicodeString::replace() and split() with ignorable characters like U+200B (nicolas-grekas)

### Translation

 * bug #67352 [Translation] Check XLIFF 2 target language when linting filenames (malekkadri)
 * bug #67320 [Translation] Support the official XLIFF 2.2 namespace (malekkadri)
 * bug #66980 [Translation] Fix FileDumper::dump() when another process creates the target directory (nicolas-grekas)

### Tui

 * bug #67286 [Tui] Fix widths of newer Unicode characters and emoji (nicolas-grekas)

### TwigBridge

 * bug #66990 [TwigBridge] Fix form_label() with a literal label and non-literal variables (nicolas-grekas)

### TypeInfo

 * bug #67404 [TypeInfo] Resolve keywords case-insensitively in `StringTypeResolver` (DerManoMann)

### Validator

 * bug #67070 [Validator] Fix the Video constraint for rotated videos and thumbnails (GromNaN)
 * bug #67032 [Validator] Compare integer ranges without losing precision (nicolas-grekas)
 * bug #67076 [Validator] Fix Collection with groups failing on fields that have no groups (nicolas-grekas)
 * bug #67067 [Validator] Fix Count::$divisibleBy being ignored in groups other than Default (wfatih)
 * minor #67540 [Validator] Fix Arabic validation messages and six-form plurals (malekkadri)
 * minor #66933 [Validator] Review Italian translations (mrCabez)

### VarDumper

 * bug #66966 [VarDumper] Fix source excerpts of files with CRLF line endings (nicolas-grekas)

### VarExporter

 * bug #67301 [VarExporter] Preserve named variadic arguments in lazy proxies (nicolas-grekas)

### WebProfilerBundle

 * bug #67450 [WebProfilerBundle] Check that the profiler is enabled before opening files (nicolas-grekas)
 * bug #67081 [WebProfilerBundle] Fix the toolbar hiding unhandled fetch() rejections and leaving 0 ms requests loading (nicolas-grekas)
 * bug #67028 [WebProfilerBundle] Fix dumps on pages with a CSP (nicolas-grekas)
 * bug #67016 [WebProfilerBundle] Fix the form and translation panels with Twig 4 (nicolas-grekas)

### Yaml

 * security #cve-2026-109413 [Yaml] Bound recursion depth in the inline lexer (nicolas-grekas)
 * bug #67106 [Yaml] Fix dumping control characters and invalid UTF-8 in multi-line literal blocks (nicolas-grekas)
 * bug #66954 [Yaml] Fix TypeErrors, a PHP warning and wrong results for !php/const keys and merge keys (nicolas-grekas)

### Other

 * minor #67379 Add PHP 8.7 to CI (nicolas-grekas)
 * minor #67061 Refine Portuguese translations in validators.pt.xlf (lucascamp)
 * minor #67065 Resolve grammar and vocabulary issues in pt-PT (1PedroSoares)

## 8.1.9 (2026-10-14)

### AssetMapper

 * bug #66645 [AssetMapper] Clean up the asset being created when a compiler fails (phcorp)

### BrowserKit

 * bug #66182 [BrowserKit] Fix parsing and path matching of cookies (X-Coder264, nicolas-grekas)

### Cache

 * bug #66818 [Cache] Fix `expiresAfter()` ignoring the clock of `ArrayAdapter` (nicolas-grekas)
 * bug #66651 [Cache][FrameworkBundle] Cache the parsed expressions of `#` attributes (nicolas-grekas)

### Clock

 * bug #66833 [Clock] Fix `DatePoint` being one hour off when its reference is in the DST fall-back hour (nicolas-grekas)
 * bug #66831 [Clock] Fix `DatePoint` keeping the current time of day for dates with a relative part (nicolas-grekas)
 * bug #66708 [Clock] Fix `new DatePoint()` being one hour off during the DST fall-back hour (nicolas-grekas)
 * bug #66707 [Clock] Fix `MockClock::sleep()` with dates before 1970 (nicolas-grekas)

### Console

 * bug #66863 [Console] Fix the usages of invokable commands registered as services (nicolas-grekas)
 * bug #66827 [Console] Use the clock to resolve relative dates in `DateTimeValueResolver` (nicolas-grekas)
 * bug #66676 [Console] Build the lazy signal listeners before a signal can interrupt an autoload (nicolas-grekas)
 * bug #66626 [Console] Fix variadic arguments and options typed with a backed enum, a uid or a date (nicolas-grekas)

### Contracts

 * bug #66610 [Contracts][HttpClient] Skip tests that rely on 500ms server pauses on Windows (nicolas-grekas)

### DependencyInjection

 * bug #66894 [DependencyInjection] Fix ignoring env var processors after resolving env vars before compilation (nicolas-grekas)
 * bug #66892 [DependencyInjection] Fix dumping strings like "50% of 100%" (nicolas-grekas)
 * bug #66790 [DependencyInjection] Align the JSON schema of service files with what the YAML loader accepts (nicolas-grekas)
 * bug #66750 [DependencyInjection] Don't reuse the cached list of bundles when the container is stale (nicolas-grekas)
 * bug #66745 [DependencyInjection] Accept empty sections in the JSON schema of service files (nicolas-grekas)
 * bug #66743 [DependencyInjection] Make the ids of anonymous services independent from the project directory (nicolas-grekas)
 * bug #66738 [DependencyInjection] Make service locator ids reproducible (nicolas-grekas)
 * bug #66596 [DependencyInjection] Fix dumping closures of "Class::method" callables (nicolas-grekas)
 * minor #66605 [DependencyInjection] Report circular parent definitions before compiler passes walk them (nicolas-grekas)

### DoctrineBridge

 * bug #66905 [DoctrineBridge] Reset a non-lazy manager instead of emptying it (HypeMC)

### ExpressionLanguage

 * bug #66727 [ExpressionLanguage] Fix discrepancies between evaluated and compiled expressions (lyrixx)
 * bug #66723 [ExpressionLanguage] Bound the depth of the parsed node tree (nicolas-grekas)
 * bug #66720 [ExpressionLanguage] Fix nesting level of chained ternaries (lazerg)
 * bug #66666 [ExpressionLanguage] Don't reuse an expression parsed with other flags (nicolas-grekas)
 * bug #66654 [ExpressionLanguage] Fix evaluating a parsed expression again after a null-safe operator short-circuited it (nicolas-grekas)

### Filesystem

 * bug #66663 [Filesystem] Fix touch() with zero timestamp (ephpicman)

### Form

 * bug #66861 [Form] Guess the enum type of private properties declared by parent classes (nicolas-grekas)
 * bug #66859 [Form] Fix `CurrencyType` with `active_at` set to null (nicolas-grekas)
 * bug #66776 [Form] Validate the data of the current step of a form flow (nicolas-grekas)
 * bug #66647 [Form] Keep the placeholder of a required ChoiceType selectable when a parent form is optional (nicolas-grekas)
 * bug #66598 [Form] Fix FormFlow mutating session data written before 8.1 (nicolas-grekas)
 * minor #66903 [Form][Validator] Fix Tagalog (tl) translations and typos (jcparucha)
 * minor #66698 [Form][Validator] Review Bulgarian translations (DRaichev)
 * minor #66648 [Form][Validator] Reviewed Greek translations (angeliszotis)
 * minor #66545 [Form][Security][Validator] Fix Urdu translations (nicolas-grekas)
 * minor #66601 [Form][Validator] Review Japanese translations (akine)
 * minor #66518 [Form] Fix Urdu translations (Anwishazaman)
 * minor #66525 [Form][Validator] Review Turkish (tr) translations (mmustafasenoglu)
 * minor #66488 [Form][Validator] Fix malformed placeholders in translations (nicolas-grekas)
 * minor #66486 [Form][Validator] Review Persian (fa) translations (amirreza-khaleghverdi)

### FrameworkBundle

 * bug #66793 [FrameworkBundle] Fix the "Cannot unset string offsets" crash in the configuration of workflows (nicolas-grekas)
 * bug #66683 [FrameworkBundle] Inject the clock into comparison and range validators (lazerg)
 * bug #66633 [FrameworkBundle] Don't let Monolog override php_errors.log: false (lazerg)
 * bug #66649 [FrameworkBundle] Make the `controller.expression_language` service lazy (nicolas-grekas)
 * bug #66569 [FrameworkBundle] Don't list aliases of abstract services in debug:autowiring (nicolas-grekas)
 * bug #66504 [FrameworkBundle][Messenger][Scheduler] Require a signature for `RedispatchMessage` and `ServiceCallMessage` (nicolas-grekas)
 * minor #66742 [FrameworkBundle] Test the meta files written by the JsonStreamer cache warmer in debug mode (nicolas-grekas)

### HttpClient

 * bug #66899 [HttpClient] Fix RetryableHttpClient::withOptions() changing the base URIs of the original client (nicolas-grekas)
 * bug #66823 [HttpClient] Fix `CachingHttpClient` storing responses as stale when their `start_time` is old (nicolas-grekas)
 * bug #66822 [HttpClient] Fix `ThrottlingHttpClient` when the response has no pause handler (nicolas-grekas)
 * bug #66556 [HttpClient] Fix using HTTP/3 with `CurlHttpClient` (nicolas-grekas)
 * bug #66468 [HttpClient] Cap the timeout passed to curl_multi_select() (dylanpulver)

### HttpFoundation

 * bug #66694 [HttpFoundation] Don't warn about request input keys nested too deeply (logosur)
 * bug #66623 [HttpFoundation] Send the RFC 10036 `Incremental` header from `EventStreamResponse` (nicolas-grekas)
 * bug #66513 [HttpFoundation] Keep the session ID when the session handler fails to read (Firehed, nicolas-grekas)
 * bug #66491 [HttpFoundation] Fix HeaderUtils::split() when a separator is a whitespace character (nicolas-grekas)

### HttpKernel

 * bug #66883 [HttpKernel] Release the services of the container when the kernel shuts down (nicolas-grekas)
 * bug #66826 [HttpKernel] Use the clock to resolve relative dates in `DateTimeValueResolver` (nicolas-grekas)
 * bug #66759 [HttpKernel] Don't trace the responses `HttpCache` cannot store as stored (nicolas-grekas)
 * bug #66703 [HttpKernel] Allow using #[Serialize] on controller classes (klezaic)
 * bug #66665 [HttpKernel] Fix HttpCache leaking an output buffer when an ESI fragment fails (nicolas-grekas)
 * bug #66662 [HttpKernel] Fix HttpCache serving a 500 instead of a 503 for stale ESI entries when the cache is locked (lyrixx)
 * bug #66631 [HttpKernel] Release the container build lock on failure path (edefimov)

### JsonPath

 * bug #66593 [JsonPath] Fix escaping of backslashes and control characters in JsonPath::key() (GabeSilvaDev)
 * bug #66563 [JsonPath] Fix anchoring and slash escaping in match() and search() (GabeSilvaDev)
 * bug #66562 [JsonPath] Fix index and slice selectors dropping null array elements (GabeSilvaDev)

### JsonStreamer

 * bug #66744 [JsonStreamer] Keep streamable resources for the compiler passes that run after StreamablePass (nicolas-grekas)

### Lock

 * bug #66604 [Lock] Fix auto-release after a failed promotion or demotion (nicolas-grekas)
 * bug #66600 [Lock] Fix the PostgreSQL stores losing track of a lock after a failed promotion or demotion (nicolas-grekas)
 * bug #66597 [Lock] Fix FlockStore keeping a closed handle after a failed promotion (nicolas-grekas)
 * bug #66477 [Lock] Fix denormalizing in XML a `Key` that has no expiring time or no state (nicolas-grekas)
 * minor #66616 [Lock] Release the locks that the store tests leave behind (nicolas-grekas)

### Mailer

 * bug #66536 [Mailer][MicrosoftGraph] Only forward headers that Graph can accept (dylanpulver)
 * bug #66462 [Mailer][Sweego] Accept fractional seconds in webhook timestamps (cestercian)

### Messenger

 * bug #66885 [Messenger] Fix `PhpSerializer::getMessageType()` when a stamp holds the message (lyrixx)
 * bug #66867 [Messenger] Route zero-delay AMQP retries to the original queue (dalerazimov)
 * bug #66825 [Messenger] Fix `PostgreSqlNotifyOnIdleListener` missing delayed messages when the timezone is ahead of UTC (nicolas-grekas)
 * bug #66779 [Messenger] Make AMQP transports only read their own queues with `--queues` (jkatruska)
 * bug #66783 [Messenger][Amqp] Fix polling an empty queue counting as a message in flight (nicolas-grekas)
 * bug #66679 [Messenger] Do not treat ack failures as handling failures (dalerazimov)
 * bug #66628 [Messenger] Fix matching AMQP publisher confirms to their message after a timeout (nicolas-grekas)
 * bug #66549 [Messenger] Fix the Doctrine transport masking commit failures (lazerg)
 * bug #66541 [Messenger] Fix losing delayed messages when retrying the message that dispatched them (nicolas-grekas)
 * bug #66521 [Messenger] Add the default stamps of a message to its replayed decoding failure (nicolas-grekas)
 * bug #66509 [Messenger] Reject decoded messages that carry non-sendable stamps and validate the stamps of unserialized envelopes (nicolas-grekas)
 * bug #66497 [Messenger] Fix skipping a message that has no original transport in `messenger:failed:retry` (nicolas-grekas)
 * bug #66496 [Messenger] Fix moving a message between transports that use different serialization formats (nicolas-grekas)
 * bug #66492 [Messenger] Route a message that `PhpSerializer` fails to decode to its own bus (nicolas-grekas)
 * bug #66480 [Messenger] Fix decoding a `ValidationStamp` that holds a `GroupSequence` (nicolas-grekas)
 * bug #66478 [Messenger] Fix recognizing a repeated error when its code does not keep its type in XML (nicolas-grekas)
 * bug #66479 [Messenger] Fix decoding in XML a `ValidationStamp` that has one group or none (nicolas-grekas)
 * bug #66471 [Messenger] Fix ack/reject of Redis messages listed by the failed messages commands (lazerg)
 * bug #66472 [Messenger] Fix losing the payload of a message without a type header when it is retried (nicolas-grekas)
 * bug #66473 [Messenger] Fix decoding in XML an `ErrorDetailsStamp` that has no `FlattenException` (nicolas-grekas)
 * bug #66474 [Messenger] Turn any error thrown while decoding into a `MessageDecodingFailedException` (nicolas-grekas)
 * bug #66475 [Messenger] Don't send handler results to transports (nicolas-grekas)
 * bug #66463 [Messenger] Fix decoding `ErrorDetailsStamp` with the XML format (nicolas-grekas)
 * bug #66464 [Messenger] Fix duplicated stamps when a message that failed to decode is decoded on replay (nicolas-grekas)
 * bug #66460 [Messenger] Fix endless retries of messages with an empty body or an undecodable stamp header (nicolas-grekas)
 * bug #66461 [Messenger] Fix acking messages that `InMemoryTransport` fails to decode (nicolas-grekas)
 * bug #66453 [Messenger] Fix workers stopping on messages that fail signature verification (nicolas-grekas)
 * bug #66452 [Messenger] Don't retry messages rejected for their signature (nicolas-grekas)
 * bug #66449 [Messenger] Keep the signature of signed messages that fail to decode (nicolas-grekas)
 * bug #66455 [Messenger] Fix decoding `ErrorDetailsStamp` with `Serializer::create()` (nicolas-grekas)
 * minor #66516 [Messenger] Recommend not decoding non-sendable stamps in `SerializerInterface::decode()` (nicolas-grekas)

### Notifier

 * bug #66838 [Notifier][Bluesky] Send the creation date of posts in UTC (nicolas-grekas)
 * bug #66814 [Notifier][PagerDuty] Keep the user payload and send the timestamp as a string (nicolas-grekas)

### ObjectMapper

 * bug #66756 [ObjectMapper] Honor the target property `#[Map]` that leaves `source` out in the reverse class map (nicolas-grekas)

### PhpUnitBridge

 * minor #66510 [PhpUnitBridge] Remove silencing of __sleep/wakeup() deprecations (nicolas-grekas)

### Process

 * bug #66696 [Process] Don't let inherited SYMFONY_DOTENV_VARS override explicitly passed env vars (KalimeroMK)
 * bug #66620 [Process] Fix waitUntil() missing output read by its own status updates (KalimeroMK)

### PsrHttpMessageBridge

 * bug #66672 [PsrHttpMessageBridge] use the empty string instead of null as an array offset (dalerazimov)

### Routing

 * bug #66798 [Routing] Align the JSON schema of route files with what the YAML loader accepts (nicolas-grekas)

### Runtime

 * minor #66659 [Runtime] Fix leaked server globals in FrankenPHP worker test (mbeccati)

### Scheduler

 * bug #66781 [Scheduler] Look inside the Envelope when describing a task (KalimeroMK)
 * bug #66573 [Scheduler] Fix processOnlyLastMissedRun() skipping every missed run after a restart (lazerg)

### Security

 * bug #66840 [Security] Fix using `OidcTokenGenerator` when symfony/clock is not installed (nicolas-grekas)
 * bug #66841 [Security] Fix using `OidcTokenHandler` when symfony/clock is not installed (nicolas-grekas)
 * bug #66808 [Security][SecurityBundle] Fix `security:oidc:generate-token` resolving `--not-before` against the real time (nicolas-grekas)
 * bug #66802 [Security] Fix logging out users without a password when the session stores their password as crc32c (nicolas-grekas)
 * bug #66796 [Security] Fix caching the OIDC discovery keys forever when the provider gives no TTL (nicolas-grekas)
 * bug #66629 [Security] Don't copy the security token of the session into logs (nicolas-grekas)
 * bug #66548 [Security] Pass only stringable request attributes to the URL generator in HttpUtils (lazerg)
 * minor #66758 [Security] Tell that the base URI of the OIDC discovery must end with a slash (nicolas-grekas)

### SecurityBundle

 * bug #66653 [SecurityBundle] Make the expression language of `#[IsGranted]` lazy (nicolas-grekas)
 * bug #66650 [SecurityBundle] Fix warming up the cache of `access_control` expressions (nicolas-grekas)

### Serializer

 * bug #66862 [Serializer][Validator] Rebuild the container when attributes on non-public members change (nicolas-grekas)
 * bug #66589 [Serializer] Fix normalizers and encoders defined as child definitions for a named serializer (HypeMC)

### String

 * bug #66572 [String] Fix wordwrap() with $cut when the string ends with the break (SulimanAbdulrazzaq)
 * bug #66503 [String] Fix width() of escape sequences with an intermediate or a digit final byte (nicolas-grekas)
 * bug #66500 [String] Fix width() of OSC sequences terminated by BEL (nicolas-grekas)
 * bug #66490 [String] Fix width() of skin tones on keycap and text-default bases, and of format characters (phcorp)
 * bug #66447 [String] Fix the width of emoji sequences and conjoining Hangul jamo (nicolas-grekas)
 * minor #66457 [String] Update wcswidth data with Unicode 18 (nicolas-grekas)

### Tui

 * bug #66688 [Tui] Fix text ending with invalid UTF-8 measuring 0 columns or being emptied (lyrixx)
 * bug #66583 [Tui] Skip the full repaint on height-only resizes in Termux (phcorp)
 * bug #66591 [Tui] Hide the cursor when its marker is above the screen (nicolas-grekas)
 * bug #66587 [Tui] Separate the blocks of a loose list item with a blank line in MarkdownWidget (phcorp)
 * bug #66578 [Tui] Improve key handling on terminals without the Kitty protocol (phcorp)
 * bug #66582 [Tui] Decode the Ctrl+letter keys tmux sends inside a bracketed paste (phcorp)
 * bug #66581 [Tui] Close truncated hyperlinks and split large lines a chunk at a time in truncateToWidth() (phcorp)
 * bug #66580 [Tui] Fix MarkdownWidget task lists, single tildes, style leaks, partial fences and loose lists (phcorp)
 * bug #66579 [Tui] Break words and lines at Unicode and CJK boundaries (phcorp)
 * bug #66577 [Tui] Split CR line endings and expand tabs before writing (phcorp)
 * bug #66576 [Tui] Read Kitty keypad keys as the keys and text they stand for (phcorp)
 * bug #66575 [Tui] Stop holding input back behind escape sequences that never complete (phcorp)
 * bug #66555 [Tui] Match a modified escape that parse() names (phcorp)
 * bug #66539 [Tui] Fix parse() and matches() of modified function keys (phcorp)
 * bug #66502 [Tui] Give no width to format characters and lone combining marks (nicolas-grekas)
 * bug #66499 [Tui] Fix wrapLineIntoChunks() returning a chunk wider than the width after wrapping at a space (nicolas-grekas)
 * bug #66446 [Tui] Measure an emoji ZWJ, modifier or tag sequence as two columns (nicolas-grekas)
 * bug #66439 [Tui] Fix slicing counting a combining mark as a column (phcorp)

### TwigBundle

 * bug #66741 [TwigBundle] Sort the templates listed by TemplateIterator (nicolas-grekas)

### Uid

 * bug #66834 [Uid] Fix the date of time-based UUIDs before 1970 that have a fractional second (nicolas-grekas)

### Validator

 * bug #66799 [Validator] Align the JSON schema of validation mapping files with what the YAML loader accepts (nicolas-grekas)
 * bug #66736 [Validator] Consider an empty string as valid in `Week` (lyrixx)
 * minor #66514 [Validator] Review Russian translations for the Audio constraint (semx)

### VarDumper

 * bug #66866 [VarDumper] Fix dumping exceptions whose trace frames contain arrays or objects in extra keys (bwoebi)

### VarExporter

 * minor #66673 [VarExporter] Fix DeepCloner snapshots changed by later writes to an ArrayObject (nicolas-grekas)

### WebProfilerBundle

 * bug #66682 [WebProfilerBundle] Serve phpinfo() as plain text when PHP runs with the CLI SAPI (lazerg)

### Yaml

 * bug #66835 [Yaml] Fix parsing timestamps with a fractional second before 1970 (nicolas-grekas)
 * bug #66830 [Yaml] Throw a ParseException on keys starting with a NUL byte when parsing mappings as objects (lazerg)
 * bug #66711 [Yaml] Fold trailing and leading white space of multi-line quoted scalars (SulimanAbdulrazzaq)
 * bug #66621 [Yaml] Do not treat quoted `<<` keys as merge keys (kevin9327)
 * bug #66602 [Yaml] Quote the `...` document end marker when dumping (nicolas-grekas)
 * bug #66592 [Yaml] Quote signed and decimal numeric strings with underscores when dumping (GabeSilvaDev)
 * bug #66567 [Yaml] Quote `.inf` and `.nan` strings when dumping (SulimanAbdulrazzaq)
 * bug #66523 [Yaml] Fix dumping tagged multi-line literal blocks (nicolas-grekas)
 * bug #66508 [Yaml] Fix round-tripping literal blocks that start with spaces-only lines (drewmt, nicolas-grekas)

### Other

 * minor #66466 Serbian translation update (Trysha-rbrn)
 * minor #66444 Use full setting name in deprecation message for consistency (cs278)

* 8.1.8 (2026-09-29)

 * bug #66436 [Mailer][Sweego] Send the Reply-To address through the dedicated API field (damient)
 * minor #66438 [Form][Validator] Review Dutch (nl) translations (michelvelswijk)
 * bug #66434 [DependencyInjection] Track env placeholders reused after a previous extension dropped them (TamasSzigeti)
 * bug #66433 [Messenger] Prevent PhpSerializer::getMessageType() from autoloading classes (nicolas-grekas)
 * bug #66417 [JsonStreamer] Escape types in generated PHP comments (thomas-chauchefoin-tob)
 * bug #66416 [DependencyInjection][Routing] Escape identifiers in generated PHP (thomas-chauchefoin-tob)
 * bug #66421 [Security] Bind discovered OIDC keys to issuers (thomas-chauchefoin-tob)
 * bug #66415 [Cache] Bind namespaces in PDO-based cache invalidation (thomas-chauchefoin-tob)
 * bug #66428 [JsonStreamer] Export the type as a literal in the generated encoding error message (nicolas-grekas)
 * minor #66429 [JsonStreamer] Fix generated readers and writers for names holding quotes (nicolas-grekas)
 * minor #66430 [FrameworkBundle] Fix the description of an empty webhook routing secret (nicolas-grekas)
 * bug #66431 [Tui] Paint lines already in the scrollback in place when overflowing content grows back (nicolas-grekas)
 * bug #66427 [DependencyInjection] Export the service id when sharing a circular wither service (nicolas-grekas)
 * bug #66426 [Cache] Escape glob characters when clearing Redis namespaces (nicolas-grekas)
 * bug #66425 [DoctrineBridge] Don't map the uuid and ulid type names to uid classes in DoctrineExtractor (lazerg)
 * bug #66422 [Security] Give each role its own node in the Mermaid dump (nicolas-grekas)
 * bug #66423 [Tui] Repaint the viewport without clearing the screen when overflowing content shrinks (nicolas-grekas)
 * bug #66424 [WebProfilerBundle] Escape the workflow diagram source and listener map in the profiler (nicolas-grekas)
 * bug #66414 [TypeInfo] Fix infinite recursion on recursive type aliases (mtarld)
 * bug #66413 [PropertyInfo] Fix quoted strings resolution in `PhpStanExtractor` with phpstan/phpdoc-parser 1.x (mtarld)
 * bug #66412 [TypeInfo] Fix `Type::union()` with `mixed` as the only non-null type (nicolas-grekas)
 * bug #66409 [DoctrineBridge] Never claim an object as a collection key type (MlleDelphine)
 * bug #66410 [ObjectMapper] Construct nested lazy-ghost targets when the mapper is decorated (dylan-rumble)
 * bug #66411 [JsonStreamer] Fix replacing templates by mixed in union types (nicolas-grekas)
 * bug #66408 [Serializer] Don't include the debug trace id in the attributes cache key (javiereguiluz)
 * minor #66407 [FrameworkBundle] Require symfony/dependency-injection ^8.1.8 (nicolas-grekas)
 * bug #66358 [JsonStreamer] Fix generic types replacement in object shapes (mtarld)
 * bug #66405 [TypeInfo] Fix printing object shape keys that contain quotes or backslashes (nicolas-grekas)
 * bug #66404 [TypeInfo] Fix printing array shape keys that contain quotes or backslashes (nicolas-grekas)
 * bug #66356 [TypeInfo] Fix object shape keys resolution in `StringTypeResolver` (mtarld)
 * bug #66366 [DependencyInjection][FrameworkBundle] Fix describing services that have env closure arguments (nicolas-grekas)
 * bug #66394 [HtmlSanitizer] Don't render comments as elements when the default action is `Allow` (nicolas-grekas)
 * bug #66393 [HtmlSanitizer] Fix `sanitizeFor()` with table-related, `image` and `plaintext` contexts (nicolas-grekas)
 * bug #66385 [Serializer][Validator] Fix compile-time discovery of attributes on non-public members (nicolas-grekas)
 * bug #66380 [TypeInfo] Fix quoted strings resolution with phpstan/phpdoc-parser 1.x (mtarld)
 * bug #66377 [TypeInfo] Fix `accepts()` of union and intersection types (mtarld)
 * bug #66357 [JsonStreamer] Fix generic types replacement in array shapes (mtarld)
 * minor #66363 [Translation] Updating and improving Albanian translations (gazi04)
 * minor #66225 [Validator] Review Albanian translations (gazi04)
 * bug #66395 [HttpKernel] Fix the log level of exceptions mapped to an HTTP status code (nicolas-grekas)
 * minor #66362 [Validator] Review Arabic translations (fadyehabamer)
 * bug #66359 [FrameworkBundle] Disable HTTP/2 push on the default HTTP client (Amoifr)
 * bug #66387 [Serializer] Fix the cache key of MetadataAwareNameConverter when the context can't be serialized (nicolas-grekas)
 * bug #66345 [Scheduler] Fix stateful schedules skipping every run when the checkpoint cannot be saved (srebb)
 * bug #66344 [Yaml] Fix tabs in block scalars and comments after empty ones (X-Coder264)
 * bug #66340 [Yaml] Fix `!!str` and `!!float` tags on block scalars (nicolas-grekas)
 * bug #66342 [Yaml] Fix several parsing edge cases (nicolas-grekas)
 * bug #66315 [Serializer] Fix quadratic time when collecting denormalization errors (thomas-chauchefoin-tob)
 * bug #66338 [DoctrineBridge] Fix DoctrineExtractor for uid types and collections indexed by custom types (MlleDelphine)
 * bug #66316 [TypeInfo] Fix array shape keys resolution in `StringTypeResolver` (mtarld)
 * bug #66319 [TypeInfo] Fix resolving unknown class constants (mtarld)
 * bug #66318 [TypeInfo] Fix resolving class keyword constants without type context (mtarld)
 * bug #66323 [Finder] Treat a .git file as the repository root in ignoreVCSIgnored() (rubas)
 * bug #66331 [HttpKernel] Don't send headers again in `HttpKernel::terminateWithException()` (nicolas-grekas)
 * bug #66317 [TypeInfo] Fix class names resolution in the global namespace (mtarld)
 * bug #66322 [HttpKernel] Fix reading the listeners of the default dispatcher from an unserialized `EventDataCollector` (nicolas-grekas)
 * minor #66287 [Validator] reviewed Polish translation units 149-165 (thunderer)
 * minor #66312 [Form][Validator] Remove needs-review-translation state from Spanish translations (abp002)
 * minor #66286 [Form] reviewed Polish translation unit 130 (thunderer)
 * bug #66309 [Validator] Prevent ffprobe option injection from video filenames (thomas-chauchefoin-tob)
 * bug #66289 [Finder] Avoid quadratic backtracking when globs contain consecutive stars (nicolas-grekas)
 * bug #66283 [Form] Stop using the deprecated any() matcher in ValidatorExtensionTrait (mbabker)
 * bug #66282 [AssetMapper] Fix CSS and JSON loaders breaking under es-module-shims (nicolas-grekas)
 * minor #66281 [WebProfilerBundle] Fix EventSource::close() on requests already finished or cleared (nicolas-grekas)
 * minor #66280 [WebProfilerBundle] Truncate long non-GET URLs in the AJAX requests table (nicolas-grekas)
 * bug #66275 [WebProfilerBundle] Mark EventSource requests as finished when closed (jmsche)
 * bug #66276 [WebProfilerBundle] Fix long URLs overflowing the AJAX requests table in the toolbar (jmsche)
 * bug #66274 [Doctrine] Resolve DBAL types through the connection instead of the static registry (GromNaN)
 * bug #66268 [SecurityBundle] Dispatch the events of firewalls sharing a context on their own dispatcher (nicolas-grekas)
 * bug #66267 [HttpClient] Align `GuzzleHttpHandler` with Guzzle when `on_headers` throws (nicolas-grekas)
 * bug #66266 [HttpClient] Fix `NativeHttpClient::stream()` skipping responses not opened yet (nicolas-grekas)
 * bug #66270 [HttpClient] Don't reject highly compressed responses (nicolas-grekas)
 * bug #66264 [Messenger] Fix a doctrine/dbal 4.5 deprecation in DoctrinePostgreSqlFilterIntegrationTest (nicolas-grekas)
 * bug #66251 [HttpFoundation] Make session handlers non-serializable (mcdruid)
 * bug #66262 [Serializer] Fix denormalizing the discriminator type property when a name converter renames it (nicolas-grekas)
 * minor #66259 [Validator] Update Swedish translation #64518 (H4wKs)
 * bug #66253 [Uid] Fix Ulid::isValid() accepting base-58 strings above 2^128 (nicolas-grekas)
 * bug #66247 [Uid] Fix comparing a Uuid with a Ulid (nicolas-grekas)
 * bug #66246 [Uid] Fix UuidV7 ordering when the clock goes backwards (nicolas-grekas)
 * bug #66228 [Messenger] Avoid priority 0 when retrying AMQP messages (X-Coder264)
 * minor #66230 [Validator] Review Indonesian audio translations (Yoruxyv)
 * bug #66241 [DependencyInjection] Fix moving tags to the outermost decorator when a decorator is decorated (nicolas-grekas)
 * minor #66232 [Validator] Fix `Range` PHPDoc to accept `\DateTimeInterface` min/max (paulferrett)
 * bug #66233 [HttpClient] Don't set CURLOPT_WRITEFUNCTION from within the write callback (nicolas-grekas)
 * bug #66222 [ErrorHandler] Remove the backtrace from the array kept by FatalError (janedbal)
 * bug #66223 [Messenger] Fix sub-second delays being lost by the Doctrine transport (wimwinterberg)
 * minor #66224 [Validator] Review Croatian translations (HypeMC)
 * minor #66221 [Translation] Reviewing french validator translations (Kevin-HESSE)
 * bug #66220 [FrameworkBundle] Fix DotenvVault corrupting a value that contains a back-reference (lazerg)
 * minor #66186 [Translation] Review Brazilian Portuguese validator messages (Kaemiemi)
 * minor #66205 [Form][Security][Validator] Review Macedonian (mk) translations (KalimeroMK)
 * bug #66208 [SecurityBundle] Make the remember-me config tree independent from the session config (nicolas-grekas)
 * bug #66202 [Workflow] Escape the hash in Mermaid labels (nicolas-grekas)
 * bug #66198 [Messenger] Fix InMemoryTransport delay when it spans a DST transition (SystematicCZ)
 * bug #66199 [Security] Keep the real role names in the labels of the Mermaid dump (javiereguiluz)
 * minor #66183 [HttpClient] Document that withOptions() rejects an unsupported option (nicolas-grekas)
 * bug #66164 [Form] Fix FormFlow creation, step fallback, backward navigation and reset (yceruto)
 * minor #66163 Remove needs-review-translation flag for Russian validators (theprogrammist)
 * minor #66156 [Validator] Add translations for the Audio constraint (nicolas-grekas)
 * bug #66145 [ErrorHandler] Use the fatal error backtrace provided by PHP 8.5 (janedbal)
 * bug #66159 [ErrorHandler] Stop recursing when the logger keeps throwing (nicolas-grekas)
 * bug #66157 [Validator] Fix the Video constraint ignoring its codec and container options (nicolas-grekas)
 * minor #66150 [Lock] Document that only the owning key can release a lock (nicolas-grekas)
 * bug #66141 [Console] Fix quadratic formatting of non-ASCII content (a-muzyka)
 * minor #66147 translation: Serbian Translation of issues 66107,66108 (Trysha-rbrn)
 * minor #66148 [Form] Review Indonesian translation for validators (Yoruxyv)
 * minor #66139 [Validator] Add missing Arabic translation for validation units (EmanFateen)
 * bug #66137 [FrameworkBundle] Cache the serializer metadata in debug mode when it comes from mapping files (nicolas-grekas)
 * minor #66128 Missing translations for Croatian (hr) (gjuric)
 * minor #66132 [Notifier] Fix the event dispatcher type of the FakeChat transports (nicolas-grekas)
 * bug #66123 [Yaml] Fix the line offset handed to nested block parsers (lazerg)
 * minor #66120 [Security] Document that user checkers run on every authentication (nicolas-grekas)
 * minor #66118 [Security] Fix the type declared for the event dispatcher (nicolas-grekas)
 * minor #66115 [Form] Review Italian translation for validators (GiuseppePuleri)
 * minor #66113 [Form] Review French translation for range bound validator (rooneyi)
 * bug #66085 [Messenger] Hold the signals until the SQS request is actually sent (nicolas-grekas)
 * bug #66080 [HttpClient] Add missing non-routable ranges to NoPrivateNetworkHttpClient (nicolas-grekas)
 * bug #66079 [Serializer] Make MetadataAwareNameConverter caches per instance (nicolas-grekas)
 * bug #66078 [HttpFoundation] Fix port stripping on IPv4-mapped IPv6 forwarded addresses (nicolas-grekas)

* 8.1.7 (2026-09-15)

 * bug #66059 [Messenger] Keep the worker running when a keepalive fails (nicolas-grekas)
 * bug #66057 [Messenger] Do not drop the Beanstalkd keepalive raised during a command (nicolas-grekas)
 * bug #66056 [Messenger] Fix keepalive on the Amazon SQS transport (nicolas-grekas)
 * bug #66049 [Messenger] Make PhpSerializer::getMessageType() agree with unserialize() (nicolas-grekas)
 * bug #66048 [HttpFoundation] Remove the ambiguity that makes HeaderUtils::split() backtrack (nicolas-grekas)
 * bug #66043 [TwigBridge] Compose form theme blocks with Twig's BlockChain when available (fabpot)
 * bug #66041 [Form] Describe the options of a type extension registered on a type extension (fabpot)
 * bug #66039 [Messenger][Amqp] Fix polling an empty queue counting as a message in flight (nicolas-grekas)
 * bug #66037 [Translation] Resolve Phrase locales by their code instead of by their name (nicolas-grekas)
 * bug #66031 [Console] Report a validation error instead of a TypeError on numeric arguments and options (tanguychenier)
 * bug #66032 [Messenger] Drop the messages queued by a failed nested dispatch (nicolas-grekas)
 * bug #66027 [AssetMapper][FrameworkBundle] Stop versioning the assets the mapper already resolved (Amoifr)
 * bug #66023 [HttpFoundation] Fix IpUtils::anonymize() for non-canonical IPv4-mapped addresses (GabeSilvaDev)
 * bug #66034 [Doctrine][Messenger] Do not lose the signals raised while fetching (nicolas-grekas)
 * bug #65995 [String] Keep the case of a leading acronym in ByteString::camel() (Amoifr)
 * bug #66003 [DoctrineBridge][FrameworkBundle][HttpKernel][TwigBundle] Escape percent signs in kernel path parameters (nicolas-grekas)
 * bug #65986 [DependencyInjection] Deep-clone only the mutable parts of a prototype definition (nicolas-grekas)
 * bug #65976 [Console] Keep messages containing malformed UTF-8 when wrapping (Meacue)
 * bug #65966 [Tui] Fix cursor jumps and partial rendering of overheight frames (ineersa)
 * bug #65963  [Finder] Only treat a leading hash as a gitignore comment and strip trailing spaces only (fabpot)
 * bug #65974 [FrameworkBundle] Fix the fatal when a cache pool cannot be cleared (nicolas-grekas)
 * bug #65967 [Mailer] Reconnect when the server closed the transmission channel (ousamabenyounes)
 * bug #65962 [Finder] Fix building the gitignore regex for files with many patterns (fabpot)
 * bug #65961 [Finder] Fix ignoreVCSIgnored() when the search directory is reached through a symlink (fabpot)
 * bug #65929 [Tui] Measure malformed UTF-8 instead of throwing (fabpot)
 * bug #65953 [Security] Do not follow redirects on the OIDC JWKS, OAuth2 introspection and CAS validation endpoints (nicolas-grekas)
 * bug #65952 [Security] Do not follow redirects on the OIDC UserInfo endpoint (nicolas-grekas)
 * bug #65923 [Messenger] Fix Beanstalkd keepalive when triggered during another command (HypeMC)
 * bug #65922 [Messenger] Fix Beanstalkd reconnect mechanism (HypeMC)
 * bug #65914 [HttpClient] Suppress warnings from failed DNS lookups (Toflar)
 * bug #65913 [Security] Read the OAuth2 verified claims as booleans (nicolas-grekas)
 * bug #65912 [Security] Read the OIDC verified claims as booleans (nicolas-grekas)
 * bug #65904 [Messenger] Fix sub-second delays being ignored by the in-memory transport (nicolas-grekas)
 * bug #65907 [Serializer] Don't reuse list items with deep_object_to_populate (nicolas-grekas)
 * bug #65906 [FrameworkBundle] Fix configuring the S/MIME encrypter cipher (nicolas-grekas)
 * bug #65893 [Cache] Don't close lock handles that are still in use when evicting a slot (nicolas-grekas)
 * bug #65889 [FrameworkBundle] Fix HTTP client request assertion matching (X-Coder264)
 * bug #65890 [FrameworkBundle] Fix referencing "lock.factory" when no default lock resource is configured (nicolas-grekas)
 * bug #65888 [Validator] Drop unreachable territory keys from IBAN formats (lazerg)
 * bug #65886 [FrameworkBundle] Fix container compilation when a JsonPath function is registered (nicolas-grekas)
 * bug #65883 [FrameworkBundle] Fix the "framework.remote-event" config node being impossible to set (nicolas-grekas)
 * bug #65881 [Security] Read the "active" member of an introspection response as a boolean (Spomky)
 * bug #65870 [Security] Answer 401 instead of 500 when the introspection request fails (Spomky)
 * bug #65867 [Cache] Add support for relay 0.50 (nicolas-grekas)
 * bug #65859 [Security] Reset the login rate limiter on successful login with a peekable limiter (lazerg)
 * bug #65861 [Tui] Fix bottom viewport rendering after content shrinks (fabpot)
 * bug #65855 [Console] Reject `#[AsCommand]` on both a class and its `__invoke()` method (nicolas-grekas)
 * bug #65851 [Console] Make method-level `#[AsCommand]` names relative to the class-level one (nicolas-grekas)
 * bug #65852 [Console] Fix signal handling of invokable commands registered through the container (nicolas-grekas)
 * bug #65846 [String] Fix localeTitle() titlecasing only the first word when the locale has no transliterator (nicolas-grekas)
 * bug #65843 [HtmlSanitizer] Drop relative URLs whose first path segment contains a colon instead of throwing (nicolas-grekas)
 * bug #65844 [Mime] Reject header names containing non-printable or non-ASCII characters (nicolas-grekas)
 * bug #65840 [Scheduler] Fix duplicated schedule message when multiple methods in a class use #[AsCronTask] (lazerg)
 * bug #65837 [PropertyInfo] Do not prefer a method returning the declaring class as the property accessor (lazerg)
 * bug #65835 [VarDumper] Fix dumping class names to the dump server (lazerg)
 * bug #65823 [String] Fix singularization of words ending in -ives (dylanpulver)
 * bug #65822 [WebProfilerBundle] Fix a TypeError when the ajax toolbar panel is missing from the page (lazerg)
 * bug #65818 [Console] Do not evaluate the command line in the zsh completion (GromNaN, nicolas-grekas)
 * bug #65811 [Console] Fix the bash completion on macOS and cover more option modes (GromNaN)
 * bug #65801 [Finder] Fix prune filters not applied to nested directories and with path excludes (nicolas-grekas)
 * bug #65795 [JsonStreamer] Fix generator stream exhaustion on chunked file reading (vlastv)
 * bug #65780 [Form] Accept UTC-equivalent timezones for date and time model data (ousamabenyounes)
 * bug #65784 [Process] Use an absolute path for the cmd.exe fallback on Windows (nicolas-grekas)
 * bug #65783 [Console] Test the shell completion scripts and fix the escaping (GromNaN)
 * bug #65779 [Messenger] Fix a crash when a Redis stream entry is not a JSON object (nicolas-grekas)
 * bug #65778 [Mime] Never emit a raw control character in a header (Spomky)
 * bug #65776 [Notifier][Vonage] Verify the payload_hash claim of signed webhooks (nicolas-grekas)
 * bug #65775 [HttpFoundation] Match paths with the DOTALL modifier (nicolas-grekas)
 * bug #65774 [Mailer][Notifier] Verify webhook signatures before parsing the payload (nicolas-grekas)
 * bug #65773 [Mailer][Sendgrid] Verify the webhook signature before parsing the payload (nicolas-grekas)
 * bug #65777 [Mime] Do not treat an "@" inside the domain as the addr-spec separator (Spomky)
 * bug #65772 [Webhook] Reject a malformed request body with a 406 instead of a 500 (nicolas-grekas)
 * bug #65769 [Mailer] Reject an empty secret in the Mailtrap, MailerSend and Sweego webhook parsers (nicolas-grekas)
 * bug #65768 [Notifier] Reject an empty secret in the Twilio webhook parser (nicolas-grekas)
 * bug #65763 [Mailer][Notifier] Reject an empty secret in the AhaSend, Mailchimp and Sweego webhook parsers (nicolas-grekas)

* 8.1.6 (2026-08-30)

 * bug #65754 [PhpUnitBridge] Fix ClockMock::hrtime() when the clock is not mocked and when the nanoseconds have leading zeros (nicolas-grekas)
 * bug #65751 [HttpClient] Reject decompression bombs (nicolas-grekas)
 * bug #65753 [HttpFoundation] Combine trusted host patterns into a single regexp (nicolas-grekas)
 * bug #65748 [PropertyInfo] Read only the doc block of a promoted property in getTypeFromConstructor() (nicolas-grekas)
 * bug #65749 [Serializer] Enforce the element type of nested scalar collections (nicolas-grekas)
 * bug #65740 [HttpClient] Reject https:// proxies that curl would connect to in cleartext (nicolas-grekas)
 * bug #65747 [RateLimiter] Cap the burst size and the duration computed from it (cs278, nicolas-grekas)
 * bug #65731 [HttpClient] Don't send the original Host header on cross-authority redirects (nicolas-grekas)
 * bug #65742 [HttpClient] Reject 3xx pushed responses (nicolas-grekas)
 * bug #65746 [Messenger] Drop trace args from FlattenException normalization (ousamabenyounes, nicolas-grekas)
 * bug #65744 [Mime] Reject an unquoted "@" in the local part of an email address (nicolas-grekas)
 * bug #65739 [Process] Ignore invalid env var names and non-scalar env values (nicolas-grekas, dionisvl)
 * bug #65738 [Process] Stop leaking CGI/FastCGI request-context vars to subprocesses (nicolas-grekas)
 * bug #65735 [Security] Avoid failing when PersistentRememberMeHandler handles a malformed cookie (Seldaek)
 * bug #65734 [Security] Reject malformed login link parameters instead of throwing a TypeError (davidszkiba, nicolas-grekas)
 * bug #65733 [Security] Remove the legacy nested unserialize() call from token and exception classes (nicolas-grekas)
 * bug #65732 [SecurityBundle] Restrict redirections to the current host when sessions are disabled (nicolas-grekas)
 * bug #65737 [HttpKernel][Security] Add allowed_classes => false to unserialize() in CacheWarmerAggregate, LoggerDataCollector, and HttpCache Store (XananasX7)
 * bug #65736 [HttpKernel] Ignore the session id that PHP kept from a previous request (nicolas-grekas)
 * bug #65730 [HttpKernel] Fix TypeError in UriSigner when the hash parameter is not a string (nicolas-grekas)
 * bug #65743 [HttpFoundation] Encode the path in the X-Accel-Redirect header (Athorcis)
 * bug #65729 [HttpFoundation] Reject reserved characters in the cookie path and domain (nicolas-grekas)
 * bug #65728 [Routing] Fix matching the "0" URL (cs278)
 * bug #65727 [Yaml] Fix a TypeError when "!!binary" is given an unparsable value (nicolas-grekas)
 * bug #65745 [Filesystem] Keep tempnam() files private when a suffix is given (iliaal)
 * bug #65726 [Filesystem] preserve source mode when copying files (nicolas-grekas)
 * bug #65741 [HttpFoundation] Reject invalid paths (nicolas-grekas)
 * bug #65725 [HttpFoundation] Fix parsing hosts and schemes in URLs (nicolas-grekas)
 * bug #65721 [Lock] Never take the reserved "__write__" member as a Redis lock token (nicolas-grekas)
 * bug #65718 [VarDumper] Escape UTF-8 encoded C1 control characters (nicolas-grekas)
 * bug #65706 [Mailer][Mailchimp] Sign the webhook URL as sent and reject a non-string mandrill_events parameter (nicolas-grekas)
 * bug #65704 [HttpClient] Drop credentials when a redirect changes the scheme (nicolas-grekas)
 * bug #65693 [Messenger] Restrict what "X-Message-Stamp-*" headers can put in an envelope (nicolas-grekas)
 * bug #65692 [Console][MonologBridge][VarDumper] Escape context strings written to the terminal (nicolas-grekas)
 * bug #65691 [VarDumper] Escape context strings in HtmlDescriptor (nicolas-grekas)
 * bug #65690 [ExpressionLanguage] Bound the nesting level of parsed expressions (nicolas-grekas)
 * bug #65689 [SecurityBundle] Use a lock for login throttling by default (nicolas-grekas)
 * bug #65686 [Serializer] Check the denormalized class is a Mime part in MimeMessageNormalizer (nicolas-grekas)
 * bug #65688 [Yaml] Bound recursion depth in the inline lexer (nicolas-grekas)
 * bug #65687 [HttpKernel] Validate the profiler token before using it as a file name (nicolas-grekas)
 * bug #65709 [Mailer][Mailgun] Reject non-string signature fields instead of throwing a TypeError (nicolas-grekas)
 * bug #65710 [Notifier][Twilio] Sign the query string as sent instead of the normalized one (nicolas-grekas)
 * bug #65716 [Notifier][Lox24] Match JSON webhook requests only (nicolas-grekas)
 * bug #65708 [Mailer][Resend] Reject a versioned signature entry without a value instead of raising a warning (nicolas-grekas)
 * bug #65712 [Notifier][Lox24] Read the webhook payload from the JSON body (nicolas-grekas)
 * bug #65675 [Mailer][Notifier] Reject webhook requests with a stale timestamp (nicolas-grekas)
 * bug #65670 [Serializer] Fix deep_object_to_populate for collections of objects (lazerg)
 * bug #65700 [Mailer][Notifier] Reject Mailgun, SendGrid and Vonage webhook requests with a stale timestamp (nicolas-grekas)
 * bug #65701 [DoctrineBridge] Restore the tolerance for outdated remember-me tokens after concurrent requests (nicolas-grekas)
 * bug #65702 [HtmlSanitizer] Compare schemes and hosts case-insensitively (nicolas-grekas)
 * bug #65677 [Security] Reject OIDC discovery endpoints that downgrade to plain HTTP (nicolas-grekas)
 * bug #65684 [Cache][HttpFoundation] Do not unmarshall values that SodiumMarshaller cannot decrypt (nicolas-grekas)
 * bug #65685 [Security] Narrow the race that lets a login link exceed max_uses (nicolas-grekas)
 * bug #65699 [Mailer] Reject Mailomat webhook requests with a stale timestamp (nicolas-grekas)
 * bug #65683 [HttpFoundation] Allow-list the values of the "X-Sendfile-Type" header (nicolas-grekas)
 * bug #65682 [HttpFoundation] Ignore session ids that are not usable as file names in MockFileSessionStorage (nicolas-grekas)
 * bug #65681 [HttpKernel] Strip cache-internal headers from backend responses in HttpCache (nicolas-grekas)
 * bug #65655 [Security] Apply "signature_properties" when a remember-me token provider is used (nicolas-grekas)
 * bug #65664 [HtmlSanitizer] Keep rejecting denied URL characters when percent-decoding yields malformed UTF-8 (nicolas-grekas)
 * bug #65679 [Messenger] Cover the headers that describe the message with the SigningSerializer signature (nicolas-grekas)
 * bug #65678 [SecurityBundle] Make the remember-me cookie follow the session cookie defaults (nicolas-grekas)
 * bug #65676 [Lock] Delete a DynamoDb lock only when the caller holds it (nicolas-grekas)
 * bug #65674 [Mailer] Use the configured secret to authenticate Postmark webhooks (nicolas-grekas)
 * bug #65666 [VarDumper] Account for PHP 8.6 deprecating `SplFileObject::getCsvControl()` (nicolas-grekas)
 * bug #65697 [VarExporter] Fix fatal error when loading code exported by versions < 8.1 (nicolas-grekas)
 * bug #65662 [HtmlSanitizer] Accept percent-encoded line breaks and tabs in the query of hostless URLs (webdevsamran)
 * bug #65660 [Cache] Respect max_execution_time in LockRegistry's wait loop (uncaught)
 * bug #65656 [Tui] Fix Tailwind font-weight and font-family utilities being treated as FIGlet fonts (sadiqk2)
 * bug #65647 [Serializer] Fix max depth counting for subclasses that inherit MaxDepth metadata (oliinykdm)
 * bug #65651 [Yaml] Quote strings that look like octal numbers when dumping (lazerg)
 * bug #65644 [Notifier] Fix escaping of MarkdownV2 markup in TelegramTransport (nicolas-grekas)
 * bug #65640 [Serializer] Let DISABLE_TYPE_ENFORCEMENT keep strings that cannot be converted (nicolas-grekas)
 * bug #65637 [Console][FrameworkBundle] Fix profiling a command stopped at ConsoleEvents::COMMAND (Spomky)
 * bug #65632 [HttpClient] Fix GuzzleHttpHandler consuming responses out of band (peter17)
 * bug #65630 [HttpKernel] Fix regression when a locale aware service is never initialized (lazerg)
 * bug #65636 [Cache] Fix authenticating to the master when using Redis Sentinel (nicolas-grekas)
 * bug #65621 [PropertyInfo] Do not prefer a static named constructor as the property mutator (nicolas-grekas)
 * bug #65619 [PropertyInfo] Do not prefer a static named constructor as the property accessor (lazerg)
 * bug #65613 [Console] Fix service arguments not resolved when a command is invoked by alias or abbreviation (lazerg)
 * bug #65607 [HttpKernel] Capture flushed content in HttpKernelBrowser (vencakrecl)
 * bug #65599 [CssSelector] Fix quadratic token probing in Reader::findPattern() (iliaal)
 * bug #65601 [VarExporter] Fix export of string parameter defaults containing escaped quotes (iliaal)
 * bug #65598 [Filesystem] Fix makeRelative() stripping leading dots when the base path is a root (iliaal)
 * bug #65597 [Filesystem] Keep tempnam() files private when a suffix is given (iliaal)
 * bug #65596 [CssSelector] Cap the nesting depth of :is() and :where() (iliaal)
 * bug #65589 [Mailer] Handle MailerSend webhooks version 2 (ovgray)

* 8.1.5 (2026-08-22)

 * bug #65541 [Serializer] Fix denormalizing mime messages typed as RawMessage (nicolas-grekas)
 * bug #65524 [Security] Match check paths given as a route alias (nicolas-grekas)
 * bug #65521 [WebProfilerBundle] Fix the mailer panel crashing when an attached file was deleted (nicolas-grekas)
 * bug #65514 [Messenger] Tell apart handler services that share the same class (nicolas-grekas)
 * bug #65506 [Validator] Fix auto-mapping strategies being ignored on inherited properties (nicolas-grekas)
 * bug #65584 [Form] Map violations to child forms named after the snake cased property (nicolas-grekas)
 * bug #65582 [CssSelector] Fix :disabled and :enabled inside nested fieldsets (nicolas-grekas)
 * bug #65579 [TypeInfo] Fix resolving constants defined on interfaces (llupa)
 * bug #65455 [Console] Do not resolve core utility parameters as command input (lazerg)
 * bug #65540 [HttpKernel] Fix caching responses that cannot provide their content (nicolas-grekas)
 * bug #65538 [Form] Fix rendering and parsing dates before the Gregorian cutover (nicolas-grekas)
 * bug #65534 [ErrorHandler] Fix leaking an exception handler when not replacing the error handler (nicolas-grekas)
 * bug #65533 [Scheduler] Reject canceled scheduled messages so async transports do not redeliver them (nicolas-grekas)
 * bug #65532 [DependencyInjection] Keep % escaping when resolving values against a resolved parameter bag (nicolas-grekas)
 * bug #65530 [Form] Apply the configured rounding mode when no scale is set (nicolas-grekas)
 * bug #65526 [HttpKernel] Restore the locale that was in use before a sub-request (nicolas-grekas)
 * bug #65525 [FrameworkBundle] Fix lint:container skipping services matched by tagged iterators (nicolas-grekas)
 * bug #65522 [Form] Do not inherit translation parameters for translatable labels and help messages (nicolas-grekas)
 * bug #65519 [DomCrawler] Detect the charset from meta tags only (nicolas-grekas)
 * bug #65517 [FrameworkBundle] Fix dispatching console events after cache:clear (nicolas-grekas)
 * bug #65516 [HttpKernel] Forward the request headers to inline rendered fragments (nicolas-grekas)
 * bug #65513 [Messenger] Ignore the option-less handler tag added by autoconfiguration (nicolas-grekas)
 * bug #65512 [HttpKernel] Ignore the session id that PHP kept from a previous request (nicolas-grekas)
 * bug #65511 [Serializer] Fix SerializedName being ignored on denormalization when the attribute has groups (nicolas-grekas)
 * bug #65510 [PhpUnitBridge] Fix finding the project root when vendor/ is a symlink (nicolas-grekas)
 * bug #65509 [Mime] Reject an unquoted "@" in the local part of an email address (nicolas-grekas)
 * bug #65508 [Intl] Follow the ICU parent locale when falling back (nicolas-grekas)
 * bug #65507 [BrowserKit] Fix decoding raw cookie values that contain a plus sign (nicolas-grekas)
 * bug #65504 [Messenger] Stop applying serialization groups and attribute filters to stamps (nicolas-grekas)
 * bug #65502 [Security] Refresh the impersonator while impersonating (nicolas-grekas)
 * bug #65501 [PropertyInfo] Fix the priority of the accessor named after the property (nicolas-grekas)
 * bug #65499 [Serializer] Fix XmlEncoder dropping the extra attributes of item elements on decode (nicolas-grekas)
 * bug #65491 [Serializer] Allow the attributes of nested discriminator maps when denormalizing (nicolas-grekas)
 * bug #65580 [Notifier] Fix SendFailedMessageToNotifierListener rejecting any notifier but the concrete one (nicolas-grekas)
 * bug #65476 [DoctrineBridge][EventDispatcher] Fix losing listeners when a lazy listener adds listeners (nicolas-grekas)
 * bug #65498 [Process] Do not wait for output when the input iterator has more data (nicolas-grekas)
 * bug #65495 [TwigBridge] Fix the broken error box around Bootstrap 4 date and time widgets (nicolas-grekas)
 * bug #65494 [Translation] Stop leaking a temporary schema copy per validated XLIFF file inside a phar (nicolas-grekas)
 * bug #65493 [Serializer] Fix XmlEncoder skipping normalizers for nested Traversable values (nicolas-grekas)
 * bug #65489 [Scheduler] Fix refreshing the checkpoint lock with a negative TTL (nicolas-grekas)
 * bug #65488 [MonologBridge] Fix NotifierHandler calling a method that NotifierInterface does not declare (nicolas-grekas)
 * bug #65487 [Messenger] Fail when messenger:consume is given no receiver (nicolas-grekas)
 * bug #65486 [Messenger] Remove the worker listeners when messenger:consume ends (nicolas-grekas)
 * bug #65485 [Mailer] Remove metadata headers from the emails sent by the SES HTTP transports (nicolas-grekas)
 * bug #65484 [HttpClient] Fix CachingHttpClient when trusted hosts are configured (nicolas-grekas)
 * bug #65483 [FrameworkBundle] Show the effective priority of tagged services in debug:container (nicolas-grekas)
 * bug #65482 [FrameworkBundle] Fix ignored --raw option of debug:router (nicolas-grekas)
 * bug #65481 [FrameworkBundle] Fix debug:config and config:dump-reference when a bundle registers services in its build method (nicolas-grekas)
 * bug #65479 [Form] Fix generating the CSRF token when the form attributes are replaced (nicolas-grekas)
 * bug #65474 [DependencyInjection] Fix compiling nested service locators (nicolas-grekas)
 * bug #65473 [DependencyInjection] Fix sorting tagged services when autoconfiguration duplicates a tag (nicolas-grekas)
 * bug #65578 [Form] Apply the guessed "pattern" and "maxlength" attributes to the types rendered as text inputs (nicolas-grekas)
 * bug #65528 [Security] Track session usage when a lazy firewall reads the token (nicolas-grekas)
 * bug #65527 [Mailer] Fix emails reported twice when they are queued and sent in the same process (nicolas-grekas)
 * bug #65523 [PropertyInfo] Use the same mutator method for types and write info (nicolas-grekas)
 * bug #65520 [BrowserKit] Return the most specific cookie when several ones match (nicolas-grekas)
 * bug #65505 [Form] Apply the guessed "pattern" and "maxlength" attributes to text inputs only (nicolas-grekas)
 * bug #65496 [HttpKernel] Send the response content before terminating the kernel in the test client (nicolas-grekas)
 * bug #65492 [Serializer] Allow array indexes in the property paths of attributes when denormalizing (nicolas-grekas)
 * bug #65529 [Finder] Fix gitignore matching of negated patterns and excluded directories (nicolas-grekas)
 * bug #65546 [Scheduler] Fix infinite loop in MessageGenerator when a trigger does not move the run date forward (lazerg)
 * bug #65500 [Console] Keep backslashes preceding < and > when escaping text (nicolas-grekas)
 * bug #65542 [DependencyInjection] Detect circular references through a shared factory builder (nicolas-grekas)
 * bug #65477 [Finder] Do not report dangling symlinks as both files and directories (nicolas-grekas)
 * bug #65472 [HttpKernel] Write pending dumps to the output before dd() exits (nicolas-grekas)
 * bug #65471 [Console] Fix clearing more lines than a section holds (nicolas-grekas)
 * bug #65470 [Yaml] Fix parsing tagged block scalars inside sequences (nicolas-grekas)
 * bug #65537 [Filesystem] Fix mirror() deleting files from the origin directory (nicolas-grekas)
 * bug #65518 [Translation] Fix pushing numeric translation keys to Lokalise (nicolas-grekas)
 * bug #65547 [VarDumper] Fix division by zero when dumping a DatePeriod whose interval does not move forward (lazerg)
 * bug #65544 [Mailer] Fix the SMTP scheme check in the transport factory test case (nicolas-grekas)
 * bug #65535 [Tui] Stop delivering the rest of an over-cap paste as key events (nicolas-grekas, fabpot)
 * bug #65503 [VarDumper] Fix losing colors when dumping to php://output on the CLI (nicolas-grekas)
 * bug #65469 [Scheduler] Fix infinite loop in PeriodicalTrigger when the interval cannot move the run date forward (wazum)
 * bug #65475 [ErrorHandler] Don't autoload when resolving "`@return`" class constants (nicolas-grekas)
 * bug #65478 [Form] Replace the {{ max }} placeholder in the post_max_size error message (nicolas-grekas)
 * bug #65480 [Form] Fix the money pattern for locales that do not use ASCII digits (nicolas-grekas)
 * bug #65465 [TwigBridge] Pass a valid XML version to DOMDocument in the form layout test case (nicolas-grekas)
 * bug #65448 [HttpKernel] Fix concurrent cache warmups corrupting the deprecations log (lazerg)
 * bug #65444 [Config] Fix dumping keyless prototyped arrays of arrays in XmlReferenceDumper (nicolas-grekas)
 * bug #65441 [DependencyInjection] Skip abstract classes and interfaces in findTaggedResourceIds() (nicolas-grekas)
 * bug #65416 [Tui] Batch of bug fixes (sadiqk2, nicolas-grekas)
 * bug #65291 [Serializer] Enforce the element type of scalar collections (nicolas-grekas)
 * bug #65430 [Cache] Validate every key before deleting any in ArrayAdapter::deleteItems() (nicolas-grekas)
 * bug #65429 [Cache] Fix numeric string keys being cast to integers (nicolas-grekas)
 * bug #65425 [Yaml] Fix parsing an alias followed by a comment (eyupcanakman)
 * bug #65421 [Cache] Fix Predis ignoring the "auth" parameter set in the DSN or in the options (nicolas-grekas)
 * bug #65423 [WebProfilerBundle] Fix wrongly disabled tabs and toggles that cannot be focused (Nitram1123)
 * bug #65422 [Security] Reject malformed login link parameters instead of throwing a TypeError (nicolas-grekas)
 * bug #65419 [Console] Consume the whole escape sequence when reading autocomplete input (nicolas-grekas)
 * bug #65395 [Yaml] Do not treat an uppercase 0X prefix as hexadecimal (eyupcanakman)
 * bug #65388 [Notifier][Mercure] Add support for Mercure 0.8 (lazerg)
 * bug #65392 [DomCrawler] Fix FormField::getLabel() when the field id contains a quote (nicolas-grekas)
 * bug #65391 [DomCrawler] Read the whole content of a textarea (nicolas-grekas)
 * bug #65382 [DomCrawler] Fix matches(), closest() and children() for selectors with a combinator or a positional pseudo-class (nicolas-grekas)
 * bug #65385 [ObjectMapper] Allow #[Map] on abstract classes (nicolas-grekas)
 * bug #65379 [DoctrineBridge] Fix explicit MapEntity mapping being overwritten by a route mapping (nicolas-grekas)
 * bug #65365 [Yaml] Restore the default dump output for sequences of mappings (eissasoubhi)
 * bug #65366 [ObjectMapper] Only honor an explicitly inbound target #[Map] for the same-name copy (soyuka)
 * bug #65376 [Validator] Allow a literal # in the fragment part of Url (lazerg)
 * bug #65371 [Translation] Read CSV translations without SplFileObject (nicolas-grekas)
 * bug #65372 [HttpFoundation] Declare create_sid() on session handlers (nicolas-grekas)
 * bug #65367  Fix PHP 8.6 deprecations (nicolas-grekas)
 * bug #65363 [MonologBridge] Release command data in ConsoleCommandProcessor when the command terminates (tomsommer)
 * bug #65352 [Mailer] Reconnect after a timeout to avoid SMTP response desync (ousamabenyounes)
 * bug #65347 [Tui] Ignore arbitrary hex lengths Color cannot use (sadiqk2)
 * bug #65354 [Serializer] Throw on XML data without a root node (nicolas-grekas)
 * bug #65344 [Tui] Keep horizontal layout inside the available columns (sadiqk2)
 * bug #65341 [Tui] Enforce the paste cap when the end marker is split across reads (sadiqk2)
 * bug #65330 [Tui] Stop a column slice at a wide character instead of taking later columns (sadiqk2)
 * bug #65331 [Tui] Match ctrl+alt+<letter> in its CSI u encoding too (sadiqk2)
 * bug #65321 [Console] Resolve UIDs whatever their format (MatTheCat)
 * bug #65315 [Translation] Do not extract messages from classes merely named TranslatableMessage (nicolas-grekas)
 * bug #65314 [HttpClient] Fix abandoned wrapped response throwing on destruct (nicolas-grekas)
 * bug #65311 [HttpClient] Fix mis-armed consumption guard in AsyncResponse::stream() (nicolas-grekas)
 * bug #65309 [VarExporter] Split Exporter::export() so it stops crashing the PHP 8.5 JIT compiler (petrdobr)
 * bug #65305 [Messenger] Handle synchronous batch nack (eissasoubhi)
 * bug #65303 [FrameworkBundle] Do not leak the response body from `assertResponseRedirects()` when not verbose (nicolas-grekas)
 * bug #65296 [DoctrineBridge] Fix removing lazy listeners by object (eissasoubhi)
 * bug #65294 [ObjectMapper] Fix reusing an already mapped object for a different target (ousamabenyounes)
 * bug #62352 [Serializer] Convert the elements of scalar collections (nicolas-grekas)
 * bug #65288 [Cache] Fix stampede protection not being disabled on CLI (nicolas-grekas)
 * bug #65280 [FrameworkBundle] Wire the webhook request parser with the configured header names (nicolas-grekas)
 * bug #65274 [Mailer][Notifier] Avoid retaining messages without the profiler (eissasoubhi)
 * bug #65278 [FrameworkBundle] Reset the notification logger listener between messages (nicolas-grekas)
 * bug #65276 [Tui] Clamp borders that do not fit their container (nicolas-grekas)
 * bug #65271 [DependencyInjection] Fix circular references through expressions (eissasoubhi)
 * bug #65273 [Notifier][Sevenio] Fix successful sends being reported as failures (lazerg)
 * bug #65266 [Tui] Track descendant positions of cached horizontal layout children (fabpot)
 * bug #65275 [PropertyInfo] Ignore methods that only look like accessors (nicolas-grekas)
 * bug #65268 [Tui] Reuse cached subtrees during vertical layout (fabpot)
 * bug #65263 [Console] Keep falsy answers when collecting an array with #[Ask] (sadiqk2)
 * bug #65264 [Mime] Do not drop the last line of a resource-backed message (sadiqk2)
 * bug #65265 [Uid] Compare times by value in MockUuidFactory (sadiqk2)
 * bug #65262 [AssetMapper] Include front controller in dev asset URLs (eissasoubhi)
 * bug #65260 [Messenger][AmazonSqs] Support queue URLs from the aws-cn and aws-eusc partitions (bhavin-nakrani)
 * bug #65255 [Tui] Fix column width accounting (sadiqk2)
 * bug #65254 [Tui] Fix stdin framing and key id decoding (sadiqk2)
 * bug #65258 [Console] Restore the catchExceptions state after running a command message (KevinMartinsDev)
 * bug #65252 [HttpFoundation] Combine trusted host patterns into a single regexp (nicolas-grekas)
 * bug #65250 [DependencyInjection] Fix class-level tag attributes being overridden by interface-level ones (nicolas-grekas)
 * bug #65249 [DependencyInjection][HttpKernel] Fix undefined variable when locking the container build fails early (javiereguiluz)
 * bug #65240 [WebProfilerBundle] move macros to the template root (xabbuh)
 * bug #65242 [Console] Fix parsing `#[Target]` attribute on arguments of invokable commands (HypeMC)
 * bug #65245 [Tui] Treat a zero terminal size as unknown (Bosun18)
 * bug #65244 [Tui] Fix stop() scrolling the top of the frame off the screen (Bosun18)
 * bug #65239 [Console] Fix terminator handling in the image protocols (nicolas-grekas)
 * bug #65196 [Console] Fix decoding chunked Kitty graphics payloads (sadiqk2)
 * bug #65197 [Console] Fix writing one-shot iterables to a CombinedOutput (sadiqk2)

* 8.1.4 (2026-08-07)

 * bug #65193 [RateLimiter] Cap the burst size and the duration computed from it (cs278)
 * bug #65183 [Intl] Honor the expiry date of currencies that have no start date (sadiqk2)
 * bug #65184 [Form] Distinguish active_at from not_active_at in the CurrencyType choice list cache (sadiqk2)
 * bug #65191 [PhpUnitBridge] Don't return a non-callable from getPhpUnitErrorHandler() (sadiqk2)
 * bug #65187 [HttpFoundation] Treat a UriSigner expiration of 0 as a date, not as no expiry (sadiqk2)
 * bug #65180 [HttpKernel] Fix failing reset methods preventing later services from resetting (javiereguiluz)
 * bug #64982 [PropertyInfo] Do not report a non-public mutator as writable (nicolas-grekas)
 * bug #65174 [Tui] Keep ANSI codes ordered when slicing across a color change (smnandre)
 * bug #65177 [HttpClient] Fix `GuzzleHttpHandler` crashing with `guzzlehttp/guzzle` ^8.0 (peter17)
 * bug #65128 [Mime] Escape backslashes in Address::getEncodedName() (munzzyy)
 * bug #65154 [ObjectMapper] Fix target property mappings dropped when the source carries metadata (ousamabenyounes)
 * bug #65167 [Serializer] Align union member order between the legacy and TypeInfo paths (ousamabenyounes)
 * bug #65172 [DependencyInjection] Don't keep partially-configured shared services when their setup fails (javiereguiluz)
 * bug #65169 [DoctrineBridge] fix compatibility with DBAL < 4.5 (xabbuh)
 * bug #65150 [Tui] Render raw HTML in MarkdownWidget instead of dropping it (lazerg)
 * bug #65141 [ObjectMapper] Skip nested mapping when no target fits the destination property type (lazerg)
 * bug #65131 [FrameworkBundle] Fix "cache:clear" failing when the cache dir is rebuilt concurrently (ousamabenyounes)
 * bug #65142 [ObjectMapper] Fix the class-level mapping of another target being applied (lazerg)
 * bug #65149 [DependencyInjection] Resolve factories on "service_container" against the concrete container class (lazerg)
 * bug #65116 [Lock] Fix a released read lock letting a new read lock through while a write lock is held (Zombaya)
 * bug #65133 [DependencyInjection] Fix ParameterBag::clear() leaving stale deprecations and resolution state (javiereguiluz)
 * bug #65122 [Messenger] Re-send original payload when retrying undecodable messages (SystematicCZ)
 * bug #65125 [Serializer] Fix FILTER_BOOL breaking union type denormalization (eliot488995568)
 * bug #65120 [DependencyInjection] Fix `#[Autoconfigure]` being processed twice for PSR-4-discovered abstract types (javiereguiluz)
 * bug #65113 [DependencyInjection] Fix instantiating a lazy proxy for an inline definition (nicolas-grekas)
 * bug #65112 [DependencyInjection] Fix misleading error messages for invalid "proxy" tags (nicolas-grekas)
 * bug #65111 [DependencyInjection] Fix generating one proxy class per set of "proxy" tags (nicolas-grekas)
 * bug #65109 [DependencyInjection] Honor the interface passed to #[Lazy] (nicolas-grekas)
 * bug #65105 [Uid] Fix the weak-secret guard in Uuid47Transformer for secrets longer than 16 bytes (semx)
 * bug #65091 [DoctrineBridge] Close all expired connections in the idle listener (RobLogtenberg-Pay)
 * bug #65085 [Messenger] Stop the PostgreSQL transport from blocking the worker loop (bzajacc)
 * bug #65095 [WebProfilerBundle] Avoid a flash of unstyled content in the debug toolbar (wayne530)
 * bug #65100 [Translation][Lokalise] Send filter_filenames as a JSON array (nicolas-grekas)
 * bug #65099 [Mailer][Sendgrid] Map the processed event to RECEIVED (nicolas-grekas)
 * bug #65032 [JsonStreamer] Fix escaping, float precision and error reporting when writing JSON (ousamabenyounes)
 * bug #65093 [Cache][Messenger] Restore compatibility with ext-redis 5 (nicolas-grekas)
 * bug #65034 [Mailer][Resend] Handle the email.failed and email.suppressed webhook events (alexisLefebvre)
 * bug #65065 [Console] Fix column widths when a row spans columns (wazum)
 * bug #65062 [Mime] Fix corrupted CID references when one is a prefix of another (MarcinOrlowski)
 * bug #65066 [Mailer] Fix rewriting cid references of inline parts for Mailgun (nicolas-grekas)
 * bug #64696 [Config] Generate unsealed array shapes for any normalizers (ousamabenyounes)
 * bug #65060 [TwigBridge][WebProfilerBundle] Fix compatibility with Twig 4 (nicolas-grekas)
 * bug #65058 [PropertyAccess] Fix caching of null read info (javiereguiluz)
 * bug #65059 [Translation] Fix fuzzy translations and multi-line msgctxt in PO files (javiereguiluz)
 * bug #65041 [Validator] Fix File constraint skipping the mime type check when extensions and mimeTypes have no common value (nicolas-grekas)
 * bug #65049 [Translation] Do not split ICU messages on pipes in PoFileDumper (nicolas-grekas)
 * bug #65052 [PropertyInfo] Revert "bug #64990  Do not trigger legacy Type deprecat… (nicolas-grekas)

* 8.1.3 (2026-07-29)

 * bug #65036 [HttpClient] Revert " Strip Proxy-Authorization on cross-authority redirects" (GrahamCampbell)

* 8.1.2 (2026-07-29)

 * bug #65029 [JsonPath] Add limits for filter expression length and depth in JsonCrawler (alexandre-daubois)
 * bug #65028 [HttpClient] Fail when an https proxy is configured but libcurl cannot use it (nicolas-grekas)
 * bug #65026 [JsonStreamer] Drop the unbounded process-global key cache in Splitter (nicolas-grekas)
 * bug #65025 [Serializer] Check the denormalized class is a Mime part in MimeMessageNormalizer (nicolas-grekas)
 * bug #65024 [SecurityBundle] Always constrain redirect targets to the current host, even without sessions (nicolas-grekas)
 * bug #65023 [HttpFoundation] Validate the characters allowed in a cookie path and domain (nicolas-grekas)
 * bug #65022 [HttpFoundation] Don't crash on a non-string signature in UriSigner (nicolas-grekas)
 * bug #65020 [HttpFoundation] Fix newline handling in server event fields (nicolas-grekas)
 * bug #65019 [HttpClient] Strip Proxy-Authorization on cross-authority redirects (nicolas-grekas)
 * bug #65011 [Cache] Add support for relay 0.40 (nicolas-grekas)
 * bug #65005 [JsonPath] Reject non-singular queries in filter comparisons (nicolas-grekas)
 * bug #65002 [JsonPath] Fix evaluating filter expressions wrapped in several parentheses (nicolas-grekas)
 * bug #65001 [HttpFoundation] Fix retry field being dropped across server event streams (nicolas-grekas)
 * bug #64999 [DependencyInjection] Restore reading "container.behavior_describing_tags" in DecoratorServicePass (nicolas-grekas)
 * bug #65008 [HttpKernel] Fix the escaping of the generated curl command (nicolas-grekas)
 * bug #65009 [HttpClient] Fix the escaping of the generated curl command (nicolas-grekas)
 * bug #65004 [HttpClient] Don't send the original Host header on cross-authority redirects (nicolas-grekas)
 * bug #64995 [Serializer] Prefer serialized name over raw property key (ousamabenyounes)
 * bug #64992 [String] Consistently return null for out-of-range offsets (javiereguiluz)
 * bug #64986 [HttpKernel] Fix the curl command when a cookie holds an array (maximilian-walter)
 * bug #64990 [PropertyInfo] Do not trigger legacy Type deprecation on getType() (saifulferoz)
 * bug #64983 [ObjectMapper] Fix nested map() reconstructing an existing target (takashiraki)
 * bug #64985 [Mailer] Fix fatal TypeError when sending a RawMessage via an API transport (Baylox)
 * bug #64975 [SecurityBundle] Let the LDAP and non-LDAP variants of an authenticator share a firewall (nicolas-grekas)
 * bug #64978 [Messenger] Reject a serialized type name that is another message's class name (nicolas-grekas)
 * bug #64662 [Console] Decorate stdout and stderr independently when a formatter is injected (jprivet-dev)
 * bug #64697 [Serializer] Keep the collection value type for iterable constructor parameters (misaert)
 * bug #64917 [Messenger] Do not wrap the Doctrine transport keepalive in a transaction (bendavies)
 * bug #64820 [Mailer][Messenger] Wrap AsyncAws exceptions into TransportException in the AmazonSqs and SES transports (voodooism, nicolas-grekas)
 * bug #64768 [Bridge][Monolog] Do not reset in ConsoleCommandProcessor (lyrixx)
 * bug #64903 [Console] Reduce buffer reallocations in FileInputHelper paste detection (jorgsowa)
 * bug #64661 [FrameworkBundle] Register the argument resolver in ConsoleCommandAssertionsTrait::runCommand (fracsi)
 * bug #64971 [Dotenv] Don't parse external env var values when resolving .env references (nicolas-grekas)
 * bug #64972 [AssetMapper] Reset the mapped asset factory between requests (pokki-deploy)
 * bug #64966 [AssetMapper] Avoid re-expanding bare importmap entries (pokki-deploy)
 * bug #64965 [Serializer] Do not read subclass discriminator attributes from base objects (pokki-deploy)
 * bug #64957 [Cache] Fix "Class Relay\Relay not found" for RedisCluster/RedisArray with tcp_keepalive (rjmackay)
 * bug #64863 [FrameworkBundle] Keep transport decorators when mock_response_factory is set (alexndlm)
 * bug #64864 [HttpKernel] Keep converting scalars of a form payload that carries an uploaded file (Amoifr)
 * bug #64825 [PhpUnitBridge] fix finding given config file name (YumeNikki101)
 * bug #64862 [ObjectMapper] Resolve a nested reverse-mapped property by the type of its destination (Amoifr)
 * bug #64781 [ObjectMapper] Keep the class-level transform/if of the target's #[Map] in the reverse class-map factory (Orkin)
 * bug #64724 [Serializer] Keep FILTER_BOOL working when ENABLE_TYPE_CONVERSION is enabled (Amoifr)
 * bug #64868 [Messenger] Avoid redispatching messages from completed batches (Gaitholabi)
 * bug #64835 [WebProfilerBundle] Fix crash when injecting the toolbar in a BinaryFileResponse (Fuck4ik)
 * bug #64659 [Console] Strip terminal control characters from displayed file names (iliaal)
 * bug #64710 [Mailer] Reject control characters in SmtpTransport::setLocalDomain() (iliaal)
 * bug #64945 [HttpFoundation] Throw when IpUtils::isPrivateIp() receives a non-canonical IP address (Amoifr)
 * bug #64670 [Config] Accept env placeholders for scalar alternatives in generated array-shapes (yvh)
 * bug #64938 [Messenger] Do not reject unknown types when no message requires signing (pokki-deploy)
 * bug #64935 [PropertyInfo] Ignore mutators with several required parameters (pokki-deploy)
 * bug #64937 [Validator] Allow `Traverse` to be inherited (MatTheCat)
 * bug #64654 [Validator] Merge target's own constraints when using #[ExtendsValidationFor] (pokki-deploy)
 * bug #64708 [DependencyInjection] Fix lazy + factory service with a leading-backslash class on PHP 8.4 (Amoifr)
 * bug #64751 [FrameworkBundle] Make `WebTestCase` enable web mode by default (MatTheCat)
 * bug #64770 [ObjectMapper] Fix explicit #[Map(target:)] being overwritten by a same-name source property (danielpilot)
 * bug #64801 [Validator] Allow null groups in ConstraintValidatorTestCase (sjh9714)
 * bug #64828 [DependencyInjection] Add supported literal option `not_found` for `imports.[*].ignore_errors` in `services.schema` and `AppReference` (kaznovac)
 * bug #64831 [FrameworkBundle] Fix valkey cache adapters ignoring `default_valkey_provider` (lazerg)
 * bug #64848 [ObjectMapper] Fix per-property #[Map(source:)] being ignored when the target property name also exists on the source (Amoifr)
 * bug #64934 [HttpClient] Do not stream empty PSR-18 request bodies (pokki-deploy)
 * bug #64931 [TwigBridge] prevent implicit string casts for translatable message objects (xabbuh)
 * bug #64905 [PropertyInfo] Fix union with mixed handling in PhpStanTypeHelper (Amoifr)
 * bug #64928 [Messenger] Strip trace from nested exceptions in ErrorDetailsStamp (pkranjcecx)
 * bug #64933 [Messenger] Fix ack/reject failing when the Redis stream entry is already deleted (pokki-deploy)
 * bug #64707 [AssetMapper] Fix crash when a remote package depends on a locally-mapped importmap entry (Amoifr)
 * bug #64655 [EventDispatcher] Fix regression in TraceableEventDispatcher invocation counting (jnahmias)
 * bug #64727 [Routing] Detect circular references in object route parameters (Amoifr)
 * bug #64932  Do not expose the `BundleAdapter` class in the `kernel.bundles` parameter (mpdude)
 * bug #64741 [Mime] Fix dropped whitespace between multiple encoded words (eyupcanakman)
 * bug #64843 [Console] Fix table borders around colspan cells and header-less tables (wazum)
 * bug #64930  Handle PHP 8.6 removing function arguments in error messages (MatTheCat)
 * bug #64847 [DoctrineBridge] Filter non-.php files in ProxyCacheWarmer::warmUp() to avoid CacheWarmerAggregate exception (semx)
 * bug #64822 [Config] Escape "*/" in generated array-shape comments (lazerg)
 * bug #64857 [Config] Escape comment-closing sequence in generated config builders (sadiqk2)
 * bug #64886 [Console] Fix two ValueError crashes on multibyte / multi-column widths (sadiqk2)
 * bug #64887 [Cache] Initialize PhpArrayAdapter before classifying keys in deleteItems() (sadiqk2)
 * bug #64897 [Messenger][AmazonSqs] Fix fatal on shutdown when the in-flight receive cannot be resumed (vadimgodev)
 * bug #64904 [ErrorHandler] Fix fatal error without args triggering an error when calling `getTraceFromString` (timacdonald)
 * bug #64914 [EventDispatcher] Clear wrappedListeners in TraceableEventDispatcher::reset() (guillaumedelre)
 * bug #64914 [EventDispatcher] Clear wrappedListeners in TraceableEventDispatcher::reset() (guillaumedelre)
 * bug #64672 [Yaml] Fix line folding after trailing backslashes in quoted strings (eyupcanakman)
 * bug #64668 [DependencyInjection] Fix env var reported as never used for a removed autowired service (eyupcanakman)
 * bug #64915 [Yaml] Fix parsing and dumping of NaN (semx)
 * bug #64918 [String] Fix AsciiSlugger::getLocale() TypeError with no locale set (eyupcanakman)
 * bug #64920 [Validator] add missing inherited options to Video constraint (xabbuh)
 * bug #64891 [TwigBridge] ensure that a label with value "0" is rendered (xabbuh)
 * bug #64889 [HttpClient] Replace the native "dechunk" stream filter with a pure PHP implementation (nicolas-grekas)
 * bug #64898 [Cache] Remove obsolete `return` instruction from classes constructors (cedric-anne)
 * bug #64895 [Dotenv] Allow multiple underscores at start (Sajito)
 * bug #64884  Fix/webprofiler mailer macros 6.4 (HecFranco)
 * bug #64877 [Validator] Reject misplaced "X" character in ISBN-10 validation (semx)
 * bug #64856 [Console] Fall back to "stty sane" when restoring the captured terminal state fails (lyrixx)
 * bug #64649 [Serializer] Fix support check for nested array items (nicolas-grekas)
 * bug #64827  jitter shouldn't make scheduler miss runs (mrossard)
 * bug #64840 [Tui] Repaint the full screen on resize so multiplexer reattaches are not blank (fabpot)
 * bug #64849 [Console] Fix SymfonyStyle questions when using output sections (javiereguiluz)
 * bug #64797 [Notifier] add handling for the Prelude bridge to UnsupportedSchemeException (xabbuh)
 * bug #64815 [Cache] Remove always-true method_exists() check in FilesystemCommonTrait::__destruct() (munzzyy)
 * bug #64794 [PropertyInfo] Prevent `PhpDocTypeHelper` to wrongly assume keys type (MatTheCat)
 * bug #64778 [Console] Fix #[MapDateTime] arguments resolved as strings by BuiltinTypeValueResolver (serhiilabs)
 * bug #64791 [Tui] Fix wrapping lines that end with whitespace followed by ANSI codes exceeding the width (fabpot)
 * bug #64783  Add additional IP ranges for RFC2544 and RFC5180 (thePanz)
 * bug #64789 [HttpFoundation] Add RFC5737 and RFC3849 to IpUtils::PRIVATE_SUBNETS (thePanz)
 * bug #64739 [PropertyInfo] Prevent `PhpDocTypeHelper` to wrongly assume keys type (MatTheCat)
 * bug #64752 [Yaml] Fix parsing of integers with a leading plus sign (eyupcanakman)
 * bug #64701  Fix Absolute URL generation by ignore tel: mailto: and other app links (tomm1996, alexander-schranz)
 * bug #64734 [Filesystem] Trim trailing whitespace from the tempnam() prefix (Amoifr)
 * bug #64732 [String] Fix splice() on multibyte strings (eyupcanakman)

* 8.1.1 (2026-06-27)

 * bug #64718 [Serializer] Fix `GetSetMethodNormalizer` denormalization of constructor only objects (mtarld)
 * data #64692 [Validator] Remove needs-review-translation state from Spanish cron e… (salvador-castro)
 * data #64698 [Validator] reviewed Polish translation unit 146 (thunderer)
 * data #64711 [Validator] Ukrainian translation update (VladyslavChernyshov)
 * data #64675 [Validator] Add translated messages for the Cron constraint (fabpot)
 * bug #64120 [Serializer] honor `csv_headers` context when `no_headers` is true (ousamabenyounes)
 * bug #64648 [Cache] Ensure RelayProxy compatibility with Relay extension 0.30.0 (nicolas-grekas)
 * bug #64225 [Serializer] Fix #[Ignore] on a getter ignoring a same-name property (eyupcanakman)
 * bug #64645 [Cache] Ensure RelayClusterProxy compatibility with Relay extension 0.30.0 (Amoifr)
 * bug #64236 [Finder] Fix recursion into stream wrapper subdirectories on Windows (eyupcanakman)
 * bug #49137 [Validator] Avoid TypeError and improve DX when null groups (alamirault)
 * bug #64640  Messenger commands don't yet make use of listable Redis capabilities (dpi)
 * bug #64635 [AssetMapper] Fix stale dev asset cache in long-running runtimes (adrianrudnik)
 * bug #64637 [Messenger] Fix `#[AsMessage]` on abstract classes (MatTheCat)
 * bug #64576 [Serializer] Fix denormalization of already-instantiated nested objects (pokki-deploy)
 * bug #63791 [ObjectMapper] Fix mapping of private properties from parent classes (Amoifr)
 * bug #64589 [ObjectMapper] Fix self-referencing property mapping (GaryPEGEOT)
 * bug #64567 [ObjectMapper] Handle N targets per source in reverse class map (soyuka)
 * bug #64404 [SecurityBundle] Fix state leak in LogoutUrlGenerator in async environments (KevinMartinsDev, nicolas-grekas)
 * data #64602 [Form][Validator] Review Hungarian translations (antalaron)
 * data #64626 [Form][Validator] Ukrainian translation review and update (VladyslavChernyshov)
 * bug #64617 [Cache][DoctrineBridge][HttpFoundation][Lock][Messenger] Restore compat with DBAL 4.5 (nicolas-grekas)
 * bug #64627 [Contracts] Add ContainerAwareInterface back, deprecated (nicolas-grekas)
 * bug #63800 [FrameworkBundle] Detect env placeholders in resolved route parameter values (Amoifr)
 * bug #64615 [Contracts] Rename ContainerAwareInterface to ContainerProviderInterface (nicolas-grekas)
 * bug #64596 [EventSourceHttpClient] Prevent re-yielding of the first chunk after reconnect (nacorp)
 * data #64597  Review Indonesian (id) translations (sawirricardo)
 * bug #64605 [Mailer] Register MicrosoftGraphTransportFactory in Transport::FACTORY_CLASSES (Amoifr)
 * data #64607 [Translation] Verify Tagalog (tl) validator strings and remove needs-… (Jerdon07)
 * bug #64595 [Cache][VarExporter] Add argument $allowNamedClosure to DeepClone to fit ext-deepclone v0.8 (nicolas-grekas)
 * bug #64588  Migrate table definitions to DBAL's `TableEditor` API (nicolas-grekas)
 * bug #64577 [ObjectMapper] Make existing-object mapping behavior consistent (kbond)
 * bug #64583 [Mailer][Bridge][MicrosoftGraphApi] Set recipients from $envelope instead of the $email headers (Pelagoss)
 * bug #64584 [ObjectMapper] Fix fatal errors on unreadable source properties (nicolas-grekas)
 * bug #64466 [ObjectMapper] Fix reverse class map throwing on unreadable source (yoye)
 * data #64578 [Form][Validator] Review Bulgarian (bg) translations (moynzzz)
 * bug #64572 [DependencyInjection] Fix decorating an event listener no longer replacing it (nicolas-grekas)
 * data #64564  Remove review state from Serbian translations (Trysha-rbrn)
 * data #64565  Remove review state from Russian translations #64512 (centaur-vova)
 * bug #64566  Harden __toString trampolines via __unserialize() (nicolas-grekas)
 * bug #64561 [VarExporter] Fix exporting objects that cannot be instantiated empty (nicolas-grekas)
 * bug #64557 [Translation] Create Crowdin files before uploading translations (MatTheCat)
 * bug #64555 [FrameworkBundle] Fix custom config directory being ignored when registering bundles (nicolas-grekas)
 * bug #64560 [FrameworkBundle] Avoid resolving all env vars when building the router request context (nicolas-grekas)
 * bug #64558 [Security] Make RoleHierarchy::getReachableRoleNames() return a list again (nicolas-grekas)
 * data #64550 [Validator] reviewed Polish translation units 143-145 (thunderer)
 * data #64551 [Form] reviewed Polish translation unit 129 (thunderer)
 * bug #64552 [Cache][FrameworkBundle] Fix warming up caches that hold a closure (nicolas-grekas)
 * bug #64549 [TwigBridge] Reject __toString trampolines in TemplatedEmail::__unserialize() (nicolas-grekas)
 * bug #64362 [Tui] Fix vertical align (sblondeau)
 * data #64544 [Validator] Review French (fr) translations for XML constraints (lacatoire)
 * bug #64474 [HttpKernel] Allow leading zeros in int request attributes (ousamabenyounes)
 * bug #64523 [DependencyInjection] Keep behavior-describing tags 'proxy' and 'container.service_subscriber.locator' on decorated services (ousamabenyounes)
 * bug #64532 [HttpKernel] Restore null-on-invalid for nullable #[Autowire(service:)] controller args (ousamabenyounes, pokki-deploy)
 * bug #64533 [Console] Render formatter tags in ChoiceQuestion default value (ousamabenyounes)
 * bug #64536 [Form] Don't re-add deleted collection entries on submit (eyupcanakman)
 * data #64542 [Form][Validator] Update Spanish translations (ThiagoMirandaLiotto)
 * data #64543 [Form][Validator] Review Croatian translations (HypeMC)
 * bug #64534 [Tui] Avoid splitting Unicode ellipsis when truncating (rahul chavan)
 * data #64526 [Form][Validator] Review and correct Arabic translation (ayyoub-afwallah)
 * bug #64527 [Tui] Truncate InputWidget prompt when wider than available columns (ousamabenyounes)
 * bug #64477 [Serializer] Keep collection value type for iterable constructor parameters (ousamabenyounes)
 * bug #64475 [AssetMapper] Render an empty import map as a JSON object (ousamabenyounes)
 * bug #64458 [Webhook] Fix Content-Type key in createRequest method (MarijnDoeve)
 * bug #64468 [HttpFoundation] Add RFC6598 Shared Address Space to IpUtils::PRIVATE_SUBNETS (derflocki)
 * bug #64452 [Translation] Copy domains metadata when moving messages to intl ones (MatTheCat)
 * bug #64424 [Form] Translate TranslatableInterface label in violation messages (Amoifr)
 * bug #64359 [Validator] Support SVG dimensions with units (Will-thom)
 * bug #64419 [HttpKernel][Security] Add allowed_classes => false to unserialize() in CacheWarmerAggregate, LoggerDataCollector, and HttpCache Store (XananasX7)
 * data #64451 [Form] Add missing translation for invalid UUID (jmsche)
 * data #64440 [Validator] fix sr-Latn validation messages and video constraint translations (Trysha-rbrn)
 * bug #64441 [FrameworkBundle] Fix dumping the debug container on `cache:clear`/`cache:warmup` (nicolas-grekas)
 * bug #64443 [DomCrawler] Remove final keyword on `ChoiceFormField::addChoice()` (syl20b)
 * data #64446 [Validator] Add translated messages for the XML constraint (nicolas-grekas)
 * bug #64449 [HttpKernel] Fix #[MapRequestPayload] being handled before #[IsGranted] (nicolas-grekas)
 * bug #64375 [Notifier] Send message to MS-Teams via Workflow (gassan)
 * bug #64429 [Mailer] Fix inline images in MandrillApiTransport by using the Content-ID as image name (ibrambe)
 * bug #64426 [HttpKernel] Fix TypeError in ResponseEvent when argument resolution throws (nicolas-grekas)
 * bug #64420 [FrameworkBundle] Fix "allow_no_handlers" being ignored on message buses (damien-bp)
 * bug #64394  Fix XMLHttpRequest URL handling in toolbar JS (Mudassar Ali)

* 8.1.0 (2026-05-29)

 * feature #64398 Shopware is backing Symfony 8.1, thanks to them! (nicolas-grekas)
 * feature #64397 Mailtrap is backing Symfony 8.1, thanks to them! (nicolas-grekas)
 * feature #64396 Les-Tilleuls.coop is backing Symfony 8.1, thanks to them! (nicolas-grekas)
 * feature #64395 TYPO3 is backing Symfony 8.1, thanks to them! (nicolas-grekas)
 * bug #64376 [Translation] Fix XLIFF 2 catalog metadata (MatTheCat)
 * bug #64386 [Dotenv] Don't truncate external env vars containing $ when referenced via ${...} indirection (nicolas-grekas)
 * bug #64388 [Yaml] Fix parsing inline anchored values (nicolas-grekas)
 * bug #64358 [ObjectMapper] Fix TargetClass generic type in ConditionCallableInterface (Mudassar Ali)
 * bug #64389 Migrate `configureSchema()` to DBAL's editor API (nicolas-grekas)
 * bug #64102 Remove usage of `Kernel::VERSION` (fabpot)

* 8.1.0-RC1 (2026-05-27)

 * security #cve-2026-48747 [Mailer] Pin Mailomat webhook signature algorithm to SHA-256 (nicolas-grekas)
 * security #cve-2026-48761 [HtmlSanitizer] Sanitize URL attributes on <object>, <applet>, <iframe>, <img>, and the URL inside <meta http-equiv="refresh"> content (nicolas-grekas)
 * security #cve-2026-48760 [HtmlSanitizer] Reject percent-encoded BiDi marks and Unicode whitespace in URLs (nicolas-grekas)
 * security #cve-2026-48736 [HttpFoundation] Block IPv6 transition forms in IpUtils::PRIVATE_SUBNETS (nicolas-grekas)
 * security #cve-2026-48736 [HttpClient] Block IPv6 transition forms in NoPrivateNetworkHttpClient (nicolas-grekas)
 * security #cve-2026-48489 [Security] Don't honor user-supplied _failure_path on failure_forward (nicolas-grekas)
 * security #cve-2026-48784 [Routing] Fix dot-segment encoding for chained "../" and "./" in generated URLs (nicolas-grekas)
 * bug #64356 [Tui] Throw when ext-zip is not installed and one tries to load a zipped figlet (nicolas-grekas)
 * bug #64355 [Console] Format message in ConsoleSectionOutput::overwrite() (nicolas-grekas)
 * bug #64349 [HttpClient] ntlm regression on authPersistNonNTLM=false connections with reset() (Dooij)
 * bug #64348 [FrameworkBundle] Allow to pass `doctrine_open_transaction_logger`’s entity manager name positionally (MatTheCat)
 * feature #64334 [Form] Add `handle_missing_data` option to opt into MissingDataHandler for absent forms (hlecorche)
 * bug #64345 [Mime][String] Reject objects in typed-string properties during __unserialize (nicolas-grekas)
 * bug #64344 [Mailer][Notifier] Harden Mailchimp signature comparison and Smsbox IP allowlist (nicolas-grekas)
 * bug #64330 [Cache] Fix strlen(null) deprecation on RelayCluster path in RedisTrait::doClear() (signor-pedro)
 * bug #64335 [Scheduler] Recover pending RecurringMessages after consumer stops midway (ousamabenyounes)
 * bug #64338 [SecurityBundle] Fix Security::login() across firewalls (ousamabenyounes)
 * bug #64347 [Process] Stop leaking CGI/FastCGI request-context vars to subprocesses (nicolas-grekas)
 * bug #64343 [Mime][RateLimiter][Routing][Security] Harden __unserialize against __toString trampolines (nicolas-grekas)
 * bug #64342 [HtmlSanitizer] Honor universal attribute sanitizers, apply maxInputLength to text contexts, document forceAttribute and allowAttribute caveats (nicolas-grekas)
 * bug #64341 [FrameworkBundle][Mailer] Harden default IP allowlist for Postmark and Brevo webhook parsers (nicolas-grekas)
 * bug #64337 [Security] Initialize lazy users before serializing them (MatTheCat)
 * bug #64346 [Runtime] Trust argv on CLI-like SAPIs to fix subprocess args (nicolas-grekas)
 * bug #64336 [Cache] Accept '_' and ':' in prefix passed to AbstractAdapter::clear() (nicolas-grekas)
 * bug #64316 [Yaml] Allow trailing newlines after the end-of-document marker (nicolas-grekas)
 * bug #64289 [Translation] Don’t check the error message to know if Lokalise keys are missing (MatTheCat)
 * bug #64208 [AssetMapper] Rewrite relative paths in `export ... from` statements (ousamabenyounes)
 * bug #64311 [DependencyInjection] Fix `service()` as invokable factory in array-based PHP config (nicolas-grekas)
 * feature #64312 [FrameworkBundle][Validator] Add `framework.validation.property_metadata_existence_check` config (nicolas-grekas)
 * bug #64310 [HttpKernel][WebProfilerBundle] Check logs priority name for both `WARNING` and `warning` (MatTheCat)
 * bug #64260 [HttpClient] Various fixes and hardenings (Lctrs)
 * bug #64234 [Tui] Fix unattached widget element styles (masskrdjn)
 * bug #64309 [FrameworkBundle] Sign transports for unrouted messages too (nicolas-grekas)
 * bug #64223 [Tui] Fix invisible border with null color in BorderPattern's inverse strategies (sblondeau)

* 8.1.0-BETA3 (2026-05-20)

 * security #cve-2026-46626 [Runtime] Fix CVE-2024-50340 patch bypass by gating argv on $_SERVER['QUERY_STRING'] (nicolas-grekas)
 * security #cve-2026-45754 [Notifier][Lox24] Reject webhooks with missing or invalid token (nicolas-grekas)
 * security #cve-2026-47212 [Notifier][Twilio] Reject webhooks with missing or invalid HMAC signature (nicolas-grekas)
 * security #cve-2026-45753 [HtmlSanitizer] Sanitize URLs in action, formaction, poster and cite attributes (nicolas-grekas)
 * security #cve-2026-45754 [Mailer][Mailjet] Reject webhooks with missing or invalid Basic credentials (alexandre-daubois)
 * security #cve-2026-45072 [TwigBridge] Fix XSS issue in CodeExtension::fileExcerpt() (nicolas-grekas)
 * security #cve-2026-45064 [HtmlSanitizer] Reject BiDi override characters and percent-encode spaces in URLs (nicolas-grekas)
 * security #cve-2026-45066 [HtmlSanitizer] Fix `allowLinkHosts`/`allowMediaHosts` bypass via URL parser differentials and `<area>` misclassification (alexandre-daubois)
 * security #cve-2026-45069 [Security] Add missing claims in `OidcTokenHandler` (alexandre-daubois)
 * bug #64301 [TwigBundle] Various fixes and hardenings (nicolas-grekas)
 * bug #64300 [TwigBridge] Fix daisyUI form layout and AppVariable locale filtering (nicolas-grekas)
 * bug #64296 [Serializer] Improve normalizer error reporting and deprecations (nicolas-grekas)
 * bug #64297 [Tui] Various fixes and hardenings (nicolas-grekas)
 * bug #64299 [TypeInfo] Harden ObjectShapeType (nicolas-grekas)
 * bug #64294 [RateLimiter] Harden calendar-aligned fixed window mode (nicolas-grekas)
 * bug #64291 [MonologBridge] Harden MailerHandler subject truncation (nicolas-grekas)
 * bug #64290 [Security] Various fixes and hardenings (nicolas-grekas)
 * bug #64287 [Translation] Various fixes and hardenings (nicolas-grekas)
 * bug #64286 [WebProfilerBundle] Various fixes and hardenings (nicolas-grekas)
 * bug #64283 [Lock] Various fixes and hardenings (nicolas-grekas)
 * bug #64285 [WebLink] Add missing `Link::AS_*` constants for `rel=preload` / `rel=modulepreload` (nicolas-grekas)
 * feature #64284 [PasswordHasher] Support stdin input and refine warning in security:hash-password (nicolas-grekas)
 * bug #64273 [HttpKernel] Various fixes and hardenings (nicolas-grekas)
 * bug #64276 [Runtime] Various fixes and hardenings (nicolas-grekas)
 * bug #64280 [Workflow] Various fixes and hardenings (nicolas-grekas)
 * bug #64275 [Routing] Fix missing HostTrait in ContentLoaderTrait (nicolas-grekas)
 * bug #64274 [SecurityBundle] Various fixes and hardenings (nicolas-grekas)
 * bug #64272 [Mailer] Preserve the sent message object as is when sending it (nicolas-grekas)
 * bug #64243 [HttpClient] Various fixes and hardenings (nicolas-grekas)
 * bug #64269 [HttpFoundation] Various fixes and hardenings (nicolas-grekas)
 * bug #64268 [FrameworkBundle] Various fixes and hardenings (nicolas-grekas)
 * bug #64263 [ExpressionLanguage] Various fixes and hardenings (nicolas-grekas)
 * bug #64262 [EventDispatcher] Various fixes and hardenings (nicolas-grekas)
 * bug #64256 [DomCrawler] Various fixes and hardenings (nicolas-grekas)
 * bug #64254 [DependencyInjection] Various fixes and hardenings (nicolas-grekas)
 * bug #64252 [AssetMapper] Various fixes and hardenings (nicolas-grekas)
 * bug #64251 [ObjectMapper] Various fixes and hardenings (nicolas-grekas)
 * bug #64250 [CssSelector] Various fixes and hardenings (nicolas-grekas)
 * bug #64249 [Form] Various fixes and hardenings (nicolas-grekas)
 * bug #64248 [Mailer] Various fixes and hardenings (nicolas-grekas)
 * bug #64239 [Validator] Various fixes and hardenings (nicolas-grekas)
 * bug #64237 [Messenger] Various fixes and hardenings (nicolas-grekas)
 * bug #64242 [TwigBridge] Require Twig to 3.25 for `EscaperRuntime` service definition (GromNaN)
 * bug #64258 [DomCrawler] Fix `ChoiceFormField::addChoice()` clobbering values on multi-selects (nicolas-grekas)
 * bug #64261 [Messenger] Fix PhpSerializer::getMessageType() when getting payload with Serializable instances (nicolas-grekas)
 * bug #64207 [MonologBridge] Fix `interactive_only` not preventing propagation (philbates35)
 * bug #64241 [JsonStreamer] Various fixes and hardenings (nicolas-grekas)
 * bug #64255 [DoctrineBridge] Various fixes and hardenings (nicolas-grekas)
 * bug #64246 [Console] Various fixes and hardenings (nicolas-grekas)
 * bug #64244 [Semaphore] Various fixes and hardenings (nicolas-grekas)
 * bug #64214 [HttpKernel] Preserve named-attribute override on Request/Session value resolvers (nicolas-grekas)
 * bug #64215 [Runtime] Fix TypeError when resolving untyped arguments (nicolas-grekas)
 * security #cve-2026-45305 [Yaml] Harden the Parser::cleanup() regexes against catastrophic backtracking (nicolas-grekas)
 * security #cve-2026-45304 [Yaml] Bound collection-alias resolution in the parser (nicolas-grekas)
 * security #cve-2026-45133 [Yaml] Bound recursion depth in the parser (nicolas-grekas)
 * security #cve-2026-45071 [DomCrawler] Fix XXE in addXmlContent() by not enabling `validateOnParse` (alexandre-daubois)
 * security #cve-2026-45068 [Mailer] Add end-of-options separator before recipients in SendmailTransport; reject addresses starting with a dash (alexandre-daubois)
 * security #cve-2026-45063 [Security] Anchor emailAddress regex to RDN boundary in X509Authenticator (alexandre-daubois)
 * security #cve-2026-45065 [Routing] Fix regex alternation anchoring in `UrlGenerator` requirement validation (alexandre-daubois)
 * security #cve-2026-45067 [Mime] Reject email addresses containing line breaks in Address (alexandre-daubois)
 * security #cve-2026-45073 [Cache] Validate the prefix given to AbstractAdapter::clear() (nicolas-grekas)
 * security #cve-2026-45077 [MonologBridge] Bind server:log to localhost by default (nicolas-grekas)
 * security #cve-2026-45755 [Mailer][Mailtrap] Reject webhooks with missing or invalid HMAC signature (alexandre-daubois)
 * security #cve-2026-45756 [JsonPath] Cap regex backtracking in `match()`/`search()` to prevent ReDoS (alexandre-daubois)
 * security #cve-2026-45074 [Security] Require configuring trusted hosts when using CAS authentication (nicolas-grekas)
 * security #cve-2026-45075 [Security][HttpKernel] Fix HEAD requests bypassing methods filter in `IsGranted`, `IsCsrfTokenValid` and `IsSignatureValid` attributes (nicolas-grekas)
 * bug #64213 [Security] Fix impersonation being deauthenticated on every request (nicolas-grekas)

* 8.1.0-BETA2 (2026-05-13)

 * bug #64198 [SecurityBundle] Allow defining security provider factories without config (hockdudu)
 * bug #64189 [FrameworkBundle] Bump Request/Session value resolver priority above EntityValueResolver (ousamabenyounes)
 * bug #64197 [Messenger] Ensure SigningSerializer won't decode before verifying the signature (nicolas-grekas)
 * bug #64195 [Security] Remove the legacy nested unserialize() call from token and exception classes (nicolas-grekas)
 * bug #64196 [Yaml] Reject non-stringables when using "!!binary" (nicolas-grekas)
 * bug #64191 [Inflector][String] Fixed singularize `traces` > `trace` (ruudk)
 * bug #64192 [Mailer] Use `hash_equals()` to compare webhook signatures for AhaSend (alexandre-daubois)
 * bug #64193 [Notifier] Use `hash_equals()` to compare webhook signatures for Vonage (alexandre-daubois)
 * bug #64180 [Messenger][Amqp] Fix support for RabbitMQ v4 by adding delayed quorum queues (Jean85)
 * bug #64187 [AssetMapper] Warn on missing bare CSS and JSON imports (ousamabenyounes)
 * feature #61936 [Messenger] Allow to respect retry strategy with `RecoverableMessageHandlingException` (VincentLanglet)
 * bug #64182 [Console] Fix signal handler scoping (jpollard3)
 * bug #64181 [Security] Preserve webserver base URL in HttpUtils::createRequest() (ousamabenyounes)
 * bug #64058 [Process] Ignore array env values before proc_open (dionisvl)
 * bug #64179 [Filesystem] preserve source mode when copying files (nicolas-grekas)
 * bug #64176 [Console] Make `ConsoleSectionOutput::overwrite()` atomic to fix sections + ProgressIndicator clear (Amoifr)
 * feature #63770 [HttpClient] Add custom DNS resolution using a decorator (peter17)
 * bug #64158 [Form] Fix array_flip() warning in expanded+multiple ChoiceType on partial submit (SAY-5)
 * feature #64156 [Validator] Add findByCodes() to ConstraintViolationListInterface (michaelthieulin)
 * feature #64160 [HttpClient] Add $allowList argument to NoPrivateNetworkHttpClient (Amoifr)
 * feature #64163 [HttpClient] Log stale-if-error fallback in CachingHttpClient (ousamabenyounes)
 * bug #64174 [Scheduler] Use stored checkpoint as base date for debug:scheduler (ousamabenyounes)
 * bug #64153 [Messenger] Drop trace args from FlattenException normalization (ousamabenyounes)
 * bug #64150 [HttpKernel] Use backend-handled request for terminate listeners in HttpCache (Toflar)
 * bug #64172 [WebProfilerBundle] Don’t try to access `RawMessage::$headers` (MatTheCat)
 * bug #64148 [Dotenv] Don't truncate OS env vars containing $ when $_ENV is unpopulated (HMAZonderland)
 * feature #60298 [Messenger][Amqp] delayed quorum queues (Miquel Fontana, miquel-angel)
 * bug #64167 [Console] Add missing `symfony/polyfill-php85` dependency (Amoifr)

* 8.1.0-BETA1 (2026-05-06)

 * feature #63751 [DependencyInjection][HttpKernel] Add support for resetting non-shared services (Pechynho)
 * feature #63689 [Routing] Allow collection prefixes to disable trailing slash on root (vvaswani)
 * feature #62127 [RateLimiter] Add calendar-aligned mode to FixedWindowLimiter (Crovitche-1623)
 * feature #64118 [Security] Revert "Add per-username login rate-limit to prevent brute-force attacks" (wouterj)
 * feature #64094 [Messenger] Deprecate `StopWorkerOnTimeLimitListener` in favor of time_limit worker option (Toflar)
 * feature #64104 [Security] Add per-username login rate-limit to prevent brute-force attacks (ayyoub-afwallah)
 * feature #63862 [Console] Use ECH sequence for block padding (Amoifr)
 * feature #64087 [HttpKernel][VarDumper][WebProfilerBundle] Forward CSP nonce to dump() instead of disabling CSP (Amoifr)
 * feature #64079 [ErrorHandler] Trigger `@method` deprecation notices for abstract classes (lacatoire)
 * feature #46654 [Serializer] Add `COLLECT_EXTRA_ATTRIBUTES_ERRORS` and full deserialization path (NorthBlue333)
 * feature #62112 [Console] Add support for OSC 9;4 escape sequence for progress reporting (canvural)
 * feature #52173 [Serializer] Add `AbstractObjectNormalizer::ENABLE_TYPE_CONVERSION` for scalar type transformation (Jeroeny)
 * feature #60008 [HttpFoundation] Add SessionHasFlashMessage test constraint (Pierstoval)
 * feature #63810 [VarDumper] Dump class-strings as class stubs with source location and static properties (lyrixx)
 * feature #63929 [TwigBundle] Add `twig.safe_class` resource tag to register safe classes for the escaper (GromNaN)
 * feature #62801 [Notifier][Prelude] Add bridge  (zairigimad)
 * feature #63727 [Form] Use `translation_domain` for expanded `ChoiceType` placeholder (eyupcanakman)
 * feature #63762 [VarDumper] Add CSP nonce support to HtmlDumper (Amoifr)
 * feature #63809 [Workflow] Add support for dumping listeners in Graphviz diagrams (lyrixx)
 * feature #63879 [JsonStreamer] Add `DateTimeZone` value object support (mtarld)
 * feature #63905 [FrameworkBundle] Add --sort option to debug:router command (Michael Thieulin)
 * feature #63907 [RateLimiter] Add `#[RateLimit]` attribute to rate limit controllers declaratively (ayyoub-afwallah)
 * feature #63925 [MonologBridge] Add `$subjectMaxLength` option to MailerHandler (Amoifr)
 * feature #63945 [Validator] Make constraint validators reentrant instead of being stateful (stof)
 * feature #64055 [Runtime] Add FRANKENPHP_RESET_KERNEL to reset the kernel between requests (nicolas-grekas)
 * feature #63988 [DependencyInjection] Support autowiring env vars as closures or `Stringable` when using `#[Autowire(env: 'FOO')]` (nicolas-grekas)
 * feature #64070 [Messenger] Release deduplication lock on definitive failure (ousamabenyounes)
 * feature #63778 [Tui] Add the component (fabpot)
 * feature #64049 [VarExporter] Deprecate Hydrator and Instantiator classes (nicolas-grekas)
 * feature #64009  Improve phpdoc types (stof)
 * feature #63910 [DependencyInjection] Allow inline Definition as factory and configurator (GromNaN)
 * feature #63943 [WebProfilerBundle] Improve toolbar accessibility for screen reader (Nitram1123)
 * feature #63912 [JsonStreamer] Improve error message when unable to encode (GaryPEGEOT)
 * feature #63695 [VarExporter] Make `DeepCloner::__serialize()` return a pure array and add `toArray()`/`fromArray()` (nicolas-grekas)
 * feature #63880 [DependencyInjection] Add #[RequiredBundle], ServicesBundle and ConsoleBundle (nicolas-grekas)
 * feature #63877 [DependencyInjection] Add AddBehaviorDescribingTagsPass (nicolas-grekas)
 * feature #63875 [EventDispatcher] Add hot-path and no-preload support to AddEventAliasesPass (nicolas-grekas)
 * feature #63710 [DependencyInjection] Add Kernel and Bundle infrastructure for HTTP-less DI-powered apps (nicolas-grekas)
 * feature #63771 [Security] Add `enforce_key_usage_verification` option to OIDC discovery (ruudk)
 * feature #60334 [Twig] Add daisyUI form layout (Oviglo)
 * feature #63742 [JsonStreamer] Add `DateInterval` value object support (mtarld)
 * feature #63745 [FrameworkBundle][HttpKernel] Deprecate `Bundle::registerCommands()` (derrabus)
 * feature #63735 [JsonStreamer] Support date time timezone (mtarld)
 * feature #63714 [Console] Add validation constraints support to `#[MapInput]` (chalasr)
 * feature #63709 [Console] Add optional PSR container parameter to `Application` (nicolas-grekas)
 * feature #57598 [Console] Expose the original input arguments and options and to unparse options (theofidry)
 * feature #52134 [HttpKernel] Add option to map empty data with `MapQueryString` and `MapRequestPayload` (Jeroeny)
 * feature #41574 [Messenger] Add AmqpPriorityStamp for per-message priority on AMQP transport (Valentin Nazarov)
 * feature #63661 [Runtime] Add FrankenPhpWorkerResponseRunner for simple response return (guillaume-sainthillier)
 * feature #63666 [Messenger] Allow configuring the service reset interval in the `messenger:consume` command via the `--no-reset` option (nicolas-grekas)
 * feature #63665 [Messenger] Add `MessageExecutionStrategyInterface` and refactor `Worker` to use it (nicolas-grekas)
 * feature #63662 [Messenger] Add a `--fetch-size` option to the `messenger:consume` command to control how many messages are fetched per iteration (nicolas-grekas)
 * feature #63663 [Contracts] Add `ContainerAwareInterface` (nicolas-grekas)
 * feature #63631 [Form] Add `labels` option to DateType to customize year/month/day sub-field labels (guillaumeVDP)
 * feature #62823 [JsonPath] Add custom function support (alexandre-daubois)
 * feature #63590 [DependencyInjection] Add support for using service stacks as decorators (nicolas-grekas)
 * feature #63595 [ObjectMapper] Add `IsNotNull` built-in condition (Nayte91)
 * feature #63612 [VarExporter] Add `DeepCloner` for COW-friendly deep cloning (nicolas-grekas)
 * feature #51379 [HttpKernel] Adding new `#[MapRequestHeader]` attribute and resolver (StevenRenaux)
 * feature #63585 [Security] Deprecate erase_credentials config, container parameter and AuthenticatorManager constructor argument (guillaumeVDP)
 * feature #62029 [Mailer][SES] Allow configuring port and tls options (adars)
 * feature #63615 [Uid] Pass invalid UID value to `InvalidArgumentException` for better debug (rela589n)
 * feature #63339 [JsonStreamer] Handle value objects (mtarld)
 * feature #63383 [ObjectMapper] Allow class FQDN arrays as TargetClass and SourceClass param (rrajkomar)
 * feature #63520 [FrameworkBundle] Allow configuring Webhook's header names and signing algo (lacatoire)
 * feature #63593 [Uid] Add Uuid47Transformer support for UUIDv7/v4 conversion (nicolas-grekas)
 * feature #63528 [TypeInfo] Resolve tentative return types (valtzu)
 * feature #63546 [Console] Add outline-style block methods to SymfonyStyle (guillaumeVDP)
 * feature #63581 [FrameworkBundle][Messenger] Deprecate "senders" nesting level in routing config (W0rma)
 * feature #63441 [HttpClient] Default CachingHttpClient's $maxTtl to 86400s to prevent eternal cache items (Lctrs, nicolas-grekas)
 * feature #63541 [HttpFoundation] Deprecate setting public properties of `Request` and `Response` objects directly (nicolas-grekas)
 * feature #63552 [Runtime] Add `SymfonyRuntime::resolveType()` for customizing how types are resolved in extending runtimes (Kingdutch)
 * feature #63481 [ErrorHandler] Allow namespace remapping in DebugClassLoader to relax the "same vendor" constraint (mpdude)
 * feature #63524 [Translation][Crowdin] Replace deprecated Upload Translations method with Import Translations (bhdnb)
 * feature #63505 [FrameworkBundle] Deprecate `terminate_on_cache_hit` http_cache option (Mynyx)
 * feature #63538 [Console] Sort suggested commands alphabetically (javiereguiluz)
 * feature #63537 [Console] Replace executeCommand() by runCommand() when testing commands (javiereguiluz)
 * feature #45553 [Translation] Extract locale fallback computation into a dedicated class (mpdude)
 * feature #63433 [HttpClient] Add `GuzzleHttpHandler` that allows using Symfony HttpClient as a Guzzle handler (nicolas-grekas)
 * feature #63465 [Translation] Add support for XLIFF PGS (Plural, Gender, and Select Module) (alexandre-daubois)
 * feature #62888 [Messenger] Route decode failures through failure handling (nicolas-grekas)
 * feature #63453 [Console][WebProfilerBundle] Trace argument value resolvers (chalasr)
 * feature #52055 [Console] Deprecate combining incompatible mode flags in `InputArgument` and `InputOption` (jnoordsij)
 * feature #52058 [Console] Allow setting a boolean default value on `InputOption::VALUE_NEGATABLE` options (jnoordsij)
 * feature #45081 [Form] Add support for submitting forms with unchecked checkboxes in request handlers (filiplikavcan)
 * feature #63443 [Console] Add customization to SymfonyStyle progressBar (guillaumeVDP)
 * feature #63451 [PropertyInfo] Add support for property hook settable types (alexandre-daubois)
 * feature #63455 [Translation] Add support for XLIFF versions 2.1 and 2.2 (alexandre-daubois)
 * feature #63427 [WebLink] : Adding `const`s for `as` attributes (ThomasLandauer)
 * feature #63426 [DependencyInjection] Deprecate named autowiring alias that don't use `#[Target]` (nicolas-grekas)
 * feature #63429 [FrameworkBundle] Add `MicroKernelTrait::$allowedEnvs` to enforce allowed values for `APP_ENV` (vincentpabst)
 * feature #61494 [Console] Allow to test the different streams at the same time with a new result-based testing API for `CommandTester` (theofidry)
 * feature #63371 [Form] Add uid_format option to EntityType (lacatoire)
 * feature #61462 [Messenger] Add `ListableReceiverInterface` support to `RedisReceiver` (mudassaralichouhan)
 * feature #49388 [CssSelector] Add `:has()` support (franckranaivo)
 * feature #63242 [FrameworkBundle] Add decoration stack to `debug:container` command (ayyoub-afwallah)
 * feature #63373 [HttpFoundation] Add `BinaryFileResponse::shouldDeleteFileAfterSend()` (lacatoire)
 * feature #49518  Create `#[Serialize]` Attribute to serialize Controller Result (Koc)
 * feature #63355 [Validator] Add ValidatorBuilder::enablePropertyMetadataExistenceCheck() (lacatoire)
 * feature #63335 [TwigBridge] Add form_flow_* helper functions (ker0x)
 * feature #63356 [FrameworkBundle] Configure custom marshaller per cache pool (mvanduijker)
 * feature #63359 [Console] Allow passing Validator constraints to `QuestionHelper` and `#[Ask]` (chalasr)
 * feature #54817 [HttpKernel] Support variadic with `#[MapRequestPayload]` (DjordyKoert)
 * feature #63360 [Validator] Add clock-awareness to comparison and range validators (lacatoire)
 * feature #63346 [Messenger][AMQP] Allow disabling default queue binding via queues option (xammmue)
 * feature #52265 [HttpClient] Configure `MockClient` if mock_response_factory has been set on a scoped client (tarjei)
 * feature #63293 [Console] Add image support to `QuestionHelper` and `#[Ask]` (chalasr)
 * feature #47969 [Filesystem] rename `Filesystem::mirror()` option `copy_on_windows` to `follow_symlinks` (maxbeckers)
 * feature #58871 [Form] `BirthdayType` has automatic `attr` when `widget` is `single_text` (nicolas-grekas)
 * feature #59202 [Semaphore] Add a semaphore store based on locks (alexander-schranz)
 * feature #47666 [Messenger] Move PostgreSQL LISTEN/NOTIFY blocking to worker idle event listener (d-ph)
 * feature #62638 [DependencyInjection] Add tag decoration support (mtarld)
 * feature #62320 [WebProfiler] add cURL copy/paste to request tab (darkweak)
 * feature #63214 [Form] Allow `ViolationMapperInterface` injection for `ValidatorExtension` and `FormTypeValidatorExtension` (ktherage)
 * feature #63304 [Contracts][DependencyInjection] Support hooked properties in ServiceMethodsSubscriberTrait (derrabus)
 * feature #63277 [Messenger] Add idle timeout option to `BatchHandlerTrait` (HypeMC)
 * feature #61458 [HttpKernel] Validate typed request attribute values before calling controllers (mudassaralichouhan)
 * feature #63274 [HttpKernel] Add `ControllerEvent::evaluate()` et al. to help with evaluating expressions or closures in controller attributes (nicolas-grekas)
 * feature #63032 [HttpKernel] Dispatch events named after controller attributes (nicolas-grekas)
 * feature #63263 [FrameworkBundle][Lock] Scope semaphore and flock stores by project dir by default (nicolas-grekas)
 * feature #61457 [FrameworkBundle] Deprecate container parameters router.request_context.scheme and .host (stollr)
 * feature #63092 [HttpKernel] Expose controller metadata throughout the request lifecycle (nicolas-grekas)
 * feature #58273  Allow usage of expressions for defining validation groups in `#[MapRequestPayload]` (Brajk19)
 * feature #63201 [Security] Add `this` to `#[IsGranted]` subject expression vars when available (valtzu)
 * feature #63181 [DependencyInjection] Add `target` parameter to `#[AsAlias]` attribute (ayyoub-afwallah)
 * feature #53559 [DomCrawler] Allow to add choices to single select (norkunas)
 * feature #53998 [Security] Add retrieval of parent role names (PierreCapel)
 * feature #62875 [Messenger] Add regex support for transport name matching in `messenger:consume` command (santysisi)
 * feature #58732 [Finder] Allow finder to set the `UNIX_PATH` flag when recursing directories (Shane McKinley)
 * feature #62754 [ExpressionLanguage] Add support for null-safe syntax for array access (cancan101)
 * feature #57365 [Validator] Add `Xml` constraint (sfmok)
 * feature #58966 [Serializer] Trigger deprecation when could not parse date with default format (alexndlm)
 * feature #57769 [Notifier] [Telegram] Add support for local API server (ahmedghanem00)
 * feature #57653 [FrameworkBundle] Allow default action in HtmlSanitizer configuration (Neirda24)
 * feature #54866 [Messenger] Added the ability to force `RedisCluster` (adideas)
 * feature #63130 [Console] Add TesterTrait::assertCommandFailed and TesterTrait::assertCommandIsInvalid helpers (darovic)
 * feature #63095 [FrameworkBundle] Add shortcut to run console command in tests (Koc)
 * feature #63097 [Security] Decouple `SameOriginCsrfTokenManager` from event listening (jprivet-dev)
 * feature #62599 [FrameworkBundle][JsonStreamer] Add default options (mtarld)
 * feature #63061 [Messenger] Add support for custom `type` in `Serializer` Transport (lyrixx)
 * feature #62885 [TypeInfo] Allow resolving object shapes (bnf)
 * feature #63183 [Console] Allow object as default for input options and arguments (chalasr)
 * feature #63157 [Security] Add support for enums in `SignatureHasher::computeSignatureHash()` (nicolas-grekas)
 * feature #63024 [ObjectMapper] Add `targetClass` on `MapCollection` transform (soyuka)
 * feature #63111 [DependencyInjection] Add argument `exclude` to `ContainerConfigurator::import()` (tilaven)
 * feature #63135 [Scheduler] Add option to order recurring messages by next run date in debug command (yoye)
 * feature #62434 [HttpKernel] deprecate the `Extension` class (xabbuh)
 * feature #63059 [Semaphore] Add `SemaphoreKeyNormalizer` (clegginabox)
 * feature #62909 [FrameworkBundle] Enable mocking non-shared services in tests (HypeMC)
 * feature #62751 [HttpClient] Add support of the persistent cURL handles (Koc)
 * feature #63121 [Translation][FramworkBundle] Allow using env vars in the list of enabled locales (nicolas-grekas)
 * feature #62566 [FrameworkBundle] Add `AbstractController::createFormFlowBuilder` (silasjoisten)
 * feature #62917 [Console] Add ArgumentResolver (chalasr)
 * feature #63090 [HttpKernel] Return attributes as a flat list when using `Controller[Arguments]Event::getAttributes(*)` (nicolas-grekas)
 * feature #63039 [PhpUnitBridge] add logic for checking for dist.xml, xml.dist and xml phpunit config (gennadigennadigennadi)
 * feature #62941 [HttpKernel] Allow the `Cache` attribute to be applied conditionally (HypeMC)
 * feature #62511 [ObjectMapper] merge nested properties when targeting the same class (soyuka)
 * feature #62835 [DependencyInjection] Allow environment variables with `.` in them (Max Baldanza)
 * feature #62957 [ObjectMapper] Throw exception for invalid transform callable (calm329, Asenar)
 * feature #62522 [FrameworkBundle][ObjectMapper] Add automatic class-map array based on map attributes (Orkin)
 * feature #63023 [Uid] Add argument `$format` to `Ulid::isValid()` (mms-uret)
 * feature #62854 [HttpClient] Add support for the `max_connect_duration` option (alexandre-daubois)
 * feature #62940 [HttpKernel] Allow using closures with the `Cache` attribute (HypeMC)
 * feature #62925 [HttpKernel] Deserialize `UploadedFile` for `#[MapRequestPayload]` (Grafikart)
 * feature #62911 [Console] Add `#[AskChoice]` attribute for interactive choice questions (yceruto)
 * feature #62939 [HttpKernel] Improve `Cache` attribute expression vars (HypeMC)
 * feature #62850 [HttpKernel] Decouple controller attributes from source code and add `ResponseEvent::getControllerAttributes()` (nicolas-grekas)
 * feature #62567 [Console] Add support for method-based commands (yceruto)
 * feature #62538 [HttpKernel] Add support for `SOURCE_DATE_EPOCH` environment variable (Charles-Édouard Coste)
 * feature #62824 [DependencyInjection][SecurityBundle] Leverage `#[AsTaggedItem]` for voters (ayyoub-afwallah)
 * feature #62339 [DependencyInjection] Deprecate default index/priority methods when defining tagged locators/iterators (nicolas-grekas)
 * feature #62792 [DoctrineBridge] Deprecate `RegisterMappingsPass::$aliasMap` (GromNaN)
 * feature #62800 [HttpKernel] Add support for bundles as compiler passes (yceruto)
 * feature #62578 [Form] Add reset button in `NavigatorFlowType` (Nayte91)
 * feature #62572 [Messenger] Use clock in `DelayStamp` and `RedeliveryStamp` instead of native time classes and methods (bluemmb)
 * feature #62483 [DependencyInjection] Deprecate invalid options when using `from_callable` (yoeunes)
 * feature #60372 [Mailer][SendGrid] add support for scheduling delivery via `send_at` API parameter (Mickael GOETZ, MrMitch)
 * feature #62322 [Security] add missing `Clear-Site-Data` directives (xabbuh)
 * feature #62390 [Mailer] Add support of ipPoolId for infobip mailer transport (jbdelhommeau)

