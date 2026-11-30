CHANGELOG
=========

8.3
---

 * Add the component
 * Add `ClientAuthenticationInterface` and its `ClientSecretBasic`, `ClientSecretPost`, `ClientSecretJwt`, `PrivateKeyJwt`, `TlsClientAuth`, `SelfSignedTlsClientAuth` and `NoClientAuthentication` implementations, and `DpopProofFactory`, in favor of the ones `symfony/security-http` deprecates
 * Add `IssuerProviderInterface`, for `PrivateKeyJwt` and `ClientSecretJwt` to name the issuer as the audience of their assertion
