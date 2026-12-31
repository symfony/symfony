CHANGELOG
=========

8.3
---

 * Throw an `LdapException` when a server size, time or administrative limit cuts a search short

8.2
---

 * Add the `$ldapUsersOnly` argument to `LdapAuthenticator` and `LdapBadge`, to bind only `LdapUser` instances against the LDAP server
 * Add arguments `$hasherFactory` and `$userClass` to `CheckLdapCredentialsListener`, to hash the presented password when an LDAP login fails and the `LdapBadge` uses `$ldapUsersOnly`
 * Make `EntryManager::update()` send only the attributes that changed since the entry was fetched

8.0
---

 * Remove the `sizeLimit` option of `AbstractQuery`
 * Remove `LdapUser::eraseCredentials()` in favor of `__serialize()`
 * Add methods for `saslBind()` and `whoami()` to `ConnectionInterface` and `LdapInterface`

7.3
---

 * Deprecate `LdapUser::eraseCredentials()` in favor of `__serialize()`
 * Add `RoleFetcherInterface` to allow roles fetching at user loading
 * Add ability to fetch LDAP roles

7.2
---

 * Add methods for `saslBind()` and `whoami()` to `ConnectionInterface` and `LdapInterface`
 * Deprecate the `sizeLimit` option of `AbstractQuery`, the option is unused

7.1
---

 * Improve error reporting during LDAP bind

7.0
---

 * Remove `{username}` parameter, use `{user_identifier}` instead

6.2
---

 * Deprecate `{username}` parameter use in favour of `{user_identifier}`

6.1
---

 * Return a 500 Internal Server Error if LDAP server in unavailable during user enumeration / authentication
 * Introduce `InvalidSearchCredentialsException` to differentiate between cases where user-provided credentials are invalid and cases where the configured search credentials are invalid

6.0
---

 * Removed `LdapUser::getUsername()` method, use `getUserIdentifier()` instead
 * Removed `LdapUserProvider::loadUserByUsername()` method, use `loadUserByIdentifier()` instead

5.3
---

 * The authenticator system is no longer experimental
 * Added caseSensitive option for attribute keys in the Entry class.

5.1.0
-----

 * Added `Security\LdapBadge`, `Security\LdapAuthenticator` and `Security\CheckLdapCredentialsListener` to integrate with the authenticator Security system

5.0.0
-----

 * Added method `move() to `EntryManagerInterface`
 * Added pagination support to the ExtLdap adapter with the pageSize query option

4.4.0
-----

 * Added the "extra_fields" option, an array of custom fields to pull from the LDAP server

4.3.0
-----

 * Added `EntryManager::move`, not implementing it is deprecated
 * Added pagination support to the ExtLdap adapter with the pageSize query option

4.2.0
-----

 * Added `EntryManager::applyOperations`
 * Added timeout option to `ConnectionOptions`

4.1.0
-----

 * Added support for adding values to multi-valued attributes
 * Added support for removing values from multi-valued attributes

4.0.0
-----

 * Removed the `LdapClient` class and the `LdapClientInterface`
 * Removed the `RenameEntryInterface` interface and merged with `EntryManagerInterface`

3.3.0
-----

 * The `RenameEntryInterface` interface is deprecated, and will be merged with `EntryManagerInterface` in 4.0.

3.1.0
-----

 * The `LdapClient` class is deprecated. Use the `Ldap` class instead.
