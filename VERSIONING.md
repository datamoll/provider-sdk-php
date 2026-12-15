# Versioning Policy

The PHP SDK follows Semantic Versioning.

- `MAJOR`: breaking public method, option, exception, or package behavior.
- `MINOR`: compatible new methods, response helpers, options, or docs.
- `PATCH`: compatible bug fixes, security fixes, and docs corrections.

SDK versions are independent from Core deploy versions. The public Provider API
contract remains the OpenAPI file at:

```text
https://docs.datamollcore.com/datamoll-external/openapi.yaml
```

For beta releases, partners should pin an exact SDK version in Composer until
the SDK reaches public GA.
