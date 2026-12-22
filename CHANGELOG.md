## Unreleased

### Features
* New API log in the collection `apiLogs` of the journal database: one record per MCP tool call (`toolCall`), write confirmation asked (`confirmation`), rejected authentication (`authFailure`), 429 (`rateLimited`) and 403 (`accessDenied`) of the MCP endpoint, and connection change (`connection`).
* An API log record has the channel, event, outcome, `contextId`, user, connection, client name and version, tool, parameters, HTTP status, error code and error, IP, country (`CF-IPCountry`), network (`X-Client-Asn`) and User-Agent. It never holds a token or a response body.
* The parameters of an API log record have their texts cut to 1 000 characters. All parameters have at most 16 384 bytes of JSON and 99 nested levels, else the record holds `{"_truncatedBytes": n}`.
* `ApiLogCollector` keeps the records of a request and sends one `ApiLogMessage` per record to `logs.messenger_transport` after the response; outside a request it sends at once. `ApiLogMessageHandler` writes the record with the `_id` from the message, so a repeated delivery writes no second document.
* Other bundles write their own records through `ApiLogCollector::recordConnectionEvent()` and `recordAuthFailure()`; an authenticator writes its rejected authentication from `onAuthenticationFailure()`.
* `ApiLogFinder` reads the API log for a host: calls, rejected authentications grouped by IP, and records grouped by hour, channel, subject, connection and operation. It reads at most `ApiLog::RETENTION_DAYS` (31) days back; a list without `to` ends now.
* The rejected authentications grouped by IP leave out `missingToken`, the first request of a client that is only about to connect, unless `failureReasons` asks for it.
* Every list of an API log group has a cap (`ApiLogHourlyGroup`, `ApiLogAuthFailureIpGroup`) and the number of distinct IPs is counted separately, so a flood of records keeps each group small.
* The countries, networks, User-Agents and IPs of an hourly API log group leave out the `connection` records, which do not come from the client. The countries, networks and User-Agents also leave out the `authFailure` records, because anyone can send a rejected token. `invalidSecretIps` holds only the IPs of the `authFailure` records with the reason `invalidSecret`, so an attempt with a wrong secret can be told apart from the calls of the owner and from an expired or revoked token.
* The hourly groups of `ApiLogFinder` have their own `maxTimeMS` of 120 s (`ApiLogFinder::HOURLY_GROUPS_MAX_TIME_MS`).
* New command `anzu:api-log:create-collection` creates `apiLogs` and its indexes, among them a TTL index of 31 days and a partial index of rejected authentications. A repeated run changes nothing; a different TTL is updated with `collMod`.
* A tool call record has an `errorCode` from `McpToolErrorCode` and the outcome that follows from it: `denied` for a tool or permission the token lacks, `limited` for the write limit, `error` otherwise. A rejection gets its code in the constructor of `McpToolCallRejectedException` and carries it in the read-only `$errorCode`.
* `AuditLogResourceHelper::excludeContentFromLogs()` keeps the request body out of the log context of a request, for a route with a secret in its body.
* New hourly summary of the API log: the mapped superclass `AbstractApiUsageHourly` holds one row per hour, channel, subject, connection and tool, with its counters and a `breakdown` JSON of countries, networks and User-Agent families.
* A new API log record and the summary keep the name of a connection without the spaces around it, so names that differ only in these spaces are one client of the statistics.
* The summary and `ApiUsageTotals` count the rejected authentications with an expired token also in `expiredTokenFailures`, so a host can leave them out of an error count; `authFailures` includes them.
* New command `anzu:api-usage:process` recomputes the summary of the last three hours and then passes the window to the anomaly detector. It rewrites only the hours whose summary changed, with multi-row inserts.
* `anzu:api-usage:process --yesterday` recomputes the previous UTC day and deletes rows older than `api_log.usage_hourly_retention_days` in batches.
* `anzu:api-usage:process --from` / `--to` recompute whole UTC days, from the first day that the API log still holds whole (30 days back) to today. Like `--yesterday`, they recompute hour by hour, without the detector, but replace every hour of the range, also one whose summary did not change. `ApiUsageProcessFacade::processDays()` throws the new `InvalidApiUsageRangeException` for other days before it changes the summary.
* A run of `anzu:api-usage:process` that finds the lock `api_usage_process` taken logs a warning. Without options it ends with 0; with `--yesterday` or `--from` / `--to` it ends with `Command::FAILURE`, so the monitor of the daily run shows a day that was not recomputed.
* `ApiUsageHourlyFinder` reads the summary: totals; a series by client or connection for the keys with most calls and the sum of the other keys, by UTC hour or by local day in `ApiUsageDaySegment` segments, where the point of a day is its local midnight also on a day when the time offset changes; statistics by user, tool, client and connection; the hourly history of a batch of connections with the calls of the given tools and their known countries, networks and User-Agent families.
* New optional service `ApiUsageAnomalyDetectorInterface`: `detect(ApiUsageProcessedHours)` gets the window and its hourly groups of all channels after the recent hours are committed, still under the lock. An exception of the detector fails the command. Without the service the command only recomputes.
* New public service `ApiUsageProcessLock` holds the lock `api_usage_process` of the recompute. A detector that runs long calls `renew()` between its steps; `false` means another process took the lock over.
* New public service `ApiLogRecordLimiter`: `isAccepted(string $key)` consumes one token of the rate limiter named by `api_log.rejected_request_rate_limiter` for the key. Without the option it accepts every record, and a lock error of the limiter accepts the record too. Other bundles limit their own records with it.
* The 403 and 429 records of the MCP endpoint pass `ApiLogRecordLimiter` per event and user, or per network of the IP without a user.
* New `ClientIpHelper::createNetworkKey(?Request $request)`: the IPv4 address or the IPv6 /64 network of the client as a rate limiter key, an empty key without a client IP.
* `UserAgentFamilyResolver` gives the family of a User-Agent: the product name, `browser` for a browser, `unknown` without a name. `resolveFamilyCounts()` adds up the counts of the User-Agents of one family, the most frequent family first and families with the same count by name.
* One key of a connection and one of a client: `ApiLogCredential::createKey()` and `McpConnection::getKey()` give `"{type}:{id}"`, `ApiLogCredential::createClientKey()` gives `"{type}:{name}"`, and `ApiUsageKeySeries::getKey()` gives the key of its connection or, without one, of its client.
* `McpConnection::toLogContext()` gives `credentialType` and `credentialId` for a log context.
* `SerializerExceptionHandler::ERROR` is public.
* `AbstractApiUsageHourly::hasCounts()` tells whether a row counts a call, write, confirmation, error, denial, limit or authentication failure; `getDigestCounters()` sums the counters of `DIGEST_COUNTER_FIELDS`, which the recompute compares with the stored rows.
* `ResourceLocker::lock()` with `blocking: false` throws `ResourceLockedException` when another process holds the lock. It extends `RuntimeException` and keeps the message `locked_by_another_process`.
* The lists of `ApiLogFinder` take request DTOs a controller reads from the query with `#[SerializeParam]`: `findCalls(ApiLogCallFilter)`, `findCallsByUser(ApiLogMyCallFilter, int $userId)` and `findAuthFailureIpGroups(ApiLogAuthFailureFilter)`. A query parameter is named like the property (`from`, `to`, `credentialType`, `outcomes`, `contextIds`, …) and a list is one parameter with comma-separated values. An unknown parameter is ignored, the order is fixed.
* `ApiLogFinder::findCallsByUser()` returns only `toolCall`, `confirmation`, `rateLimited` and `accessDenied` records, so a user does not see the ID, IP and User-Agent of an admin who revoked the connection. Without `events` it returns all four, other requested events are dropped.
* The filters carry the constraints `limit` 1–100 (20 by default), `offset` at least 0 and at most 50 `contextIds`, which `ApiLogFinder` validates before the query; an unknown enum value or date fails the deserialization with a 422.
* New serializer handler `EnumArrayHandler` for a `list<EnumInterface>` property (`#[Serialize(handler: EnumArrayHandler::class, type: X::class)]`): it reads a list of values (`null` gives `[]`) and serializes the values. A text or an unknown value fails the deserialization with a 422. OpenAPI describes it as an array of strings with the `enum` of the type.
* New serializer handler `QueryEnumArrayHandler`, an `EnumArrayHandler` for a filter filled from the query: it also reads one parameter with comma-separated values, and `''` gives `[]`.
* New serializer handler `RawObjectHandler` passes an array with keys through untouched like `RawArrayHandler`, and OpenAPI describes it as an object, not as an array. An empty array becomes an empty object `{}`, `null` stays `null`. `ApiLog::$params` uses it.

### Changes
* BC change: new config section `api_log` with `enabled`, `mongo`, `usage_hourly_entity_class`, `usage_hourly_retention_days` and `rejected_request_rate_limiter`. `enabled` defaults to `false`: nothing is sent and MCP tool calls go to `mcpLogs` as before. The `mongo` connection options default to `logs.journal.mongo`, `mongo.collection` to `apiLogs`. Without `usage_hourly_entity_class` the hourly summary, its command and `ApiUsageHourlyFinder` are not registered. `usage_hourly_retention_days` (at least 31) makes `--yesterday` delete older summary rows; without it nothing is deleted. Without `rejected_request_rate_limiter` every 403 and 429 of the MCP endpoint is written.
* BC change: deploy the consumer of `logs.messenger_transport` with this version before `api_log.enabled: true`, an older consumer cannot decode `ApiLogMessage`. Before a revert set `api_log.enabled: false`, deploy, and wait until the transport has no undelivered messages.
* BC change: run `bin/console anzu:api-log:create-collection` during the deploy, before the application pods start.
* BC change: with `api_log.enabled: true`, `McpToolCallLogger` writes to `apiLogs` instead of `mcpLogs` (the `mcp` monolog channel stays), and `get_logs_by_context` reads the tool calls from `apiLogs` with the same output fields. It reads only the collection the switch selects, so after the switch it does not show the calls recorded before it.
* BC change: `McpToolCallLogger::logCall()` takes the error code and the result of the call, `logConfirmationAsked()` takes the session.
* BC change: the hourly summary needs a concrete entity in the host that extends `AbstractApiUsageHourly`, with its table, unique key, indexes with `channel` before `hour` and migration as `src/Resources/doc/api_usage.md` describes, with the collation `utf8mb4_bin` of the column `credential_name`, and the Doctrine mapping of the bundle `Entity` namespace.
* BC change: add `ProcessApiUsageCommand` to `settings.unlocked_commands` and run `anzu:api-usage:process` every 10 minutes and once a day with `--yesterday`.
* BC change: `AnzuKernel::handle()` accepts the `X-Context-ID` header only as a valid UUID. A request with any other value gets a new generated context ID, as a request without the header does.
* BC change: `McpToolErrorResolver::resolveError()` returns the message and the error code of an exception together as the new `McpToolError`, or `null` for an unexpected exception. It replaces `resolveRejectionMessage()`; `resolveBackendMessage()` stays.
* BC change: requires `symfony/console` 7.3 or newer and, where it is installed, `symfony/rate-limiter` 7.3 or newer. Reading the API log and its hourly summary requires MongoDB 5.2 or newer.
* `RawArrayHandler::serialize()` returns `null` for `null`. Before, it threw a `SerializerException`.

## [12.4.0](https://github.com/anzusystems/common-bundle/compare/12.3.0...12.4.0) (2026-12-16)

### Features
* New option `mcp.server_title`: `McpCompilerPass` passes it to `setServerInfo()` of the server as the `title` of `serverInfo`, which `symfony/mcp-bundle` does not send. Some clients offer it as the name of a new connector. Default `null` sends no title.

## [12.3.0](https://github.com/anzusystems/common-bundle/compare/12.2.0...12.3.0) (2026-12-07)

### Features
* New `McpConnectionProviderInterface` returns the `McpConnection` an MCP request authenticated with: its auth method (`McpAuthMethod`: `oauth` or `personalAccessToken`), id, client ID and client name. A host can store it with the data a write tool changes; it serializes as an object with these four fields.
* `McpToolCallLogger` writes the connection to `Mcp tool call.` and to `mcpLogs` as `connectionAuthMethod`, `connectionId`, `connectionClientId` and `connectionClientName`, never a token. Without a provider, or outside an MCP connection, they are `null`. `client` stays the name the client reports about itself. The log tools return the new fields.

### Changes
* `HttpExceptionHandler` keeps the headers of the exception in its JSON response, e.g. `Retry-After` of a 503 and the `Retry-After` and `X-RateLimit-*` of the 429 of `McpRateLimiter`. Before, they were lost.

## [12.2.0](https://github.com/anzusystems/common-bundle/compare/12.1.2...12.2.0) (2026-11-25)

### Features
* `#[AsMcpTool(directWrite: true)]` declares a write tool for a small, idempotent and reversible change of state, e.g. taking or releasing a short-lived edit lock: it has no preview, no `previewHash` and asks for no confirmation, one call does it.
* A direct write tool stays a write tool: a token gets it only by name, read-only mode refuses it, it counts as the one write of an HTTP request, and a successful call reaches the audit log.
* A direct write tool takes one token of its `rateLimiter` before it runs, also when the tool then refuses the call.
* `McpToolDefinitionsCompilerPass` fails the container compilation with a `McpConfigurationException` when a direct write tool is `readOnly`, does not declare `destructive: false` and `idempotent: true`, names no `rateLimiter`, has a preview, or takes an input that implements `McpPreviewHashAwareInterface`.
* `McpToolDefinition::$directWrite` carries the flag, so a host can mark such tools where a token is created.
* The description of a direct write tool says that it has no preview and asks for no confirmation.

### Changes
* An `OptimisticLockException` of a direct write tool, the only write tool without a preview, answers `McpWriteRejectedException::createRecordChanged()` instead of `createPreviewStale()` with an empty tool name.

## [12.1.2](https://github.com/anzusystems/common-bundle/compare/12.1.1...12.1.2) (2026-11-24)

### Changes
* `ResourceLocker::lock()` returns at once for a name this process still holds and sets its TTL to the given `$ttl` again. Before, a second lock of the same name in one process waited for its own TTL (60 s by default), and with `blocking: false` it threw `locked_by_another_process`. One `unLock()` releases the name for every caller in the process.

## [12.1.1](https://github.com/anzusystems/common-bundle/compare/12.1.0...12.1.1) (2026-11-19)

### Changes
* The MCP write confirmation is off by default; `anzu_systems_common.mcp.write_confirmation: true` turns it on. The Code tab of Claude Desktop declares form elicitation but never shows the form, so every write of it was refused. Without the question a write still needs the `previewHash` of its preview. A host that relies on the question sets `write_confirmation: true`.

## [12.1.0](https://github.com/anzusystems/common-bundle/compare/12.0.1...12.1.0) (2026-11-16)

### Features
* `McpToolAccessChecker::getPermittedToolNamesForUser()` returns the tools whose permission a given user holds, whoever is logged in, also in a console command.
* `McpToolScope::$explicitToolNames` grants tools declared with `explicitGrant`, independent of `readToolNames`, so a scope can keep every read tool and add such a tool by name.

### Changes
* BC change: a tool declared with `explicitGrant` in `readToolNames` no longer enters the scope; name it in `explicitToolNames`.
* BC change: the bundle requires `symfony/security-bundle` `^7.3`, because `McpToolAccessChecker::getPermittedToolNamesForUser()` calls `Security::isGrantedForUser()`.

## [12.0.1](https://github.com/anzusystems/common-bundle/compare/12.0.0...12.0.1) (2026-11-11)

### Changes
* `McpToolReferenceHandler` answers an exception it does not know with a tool error that names the `contextId` of the request, instead of letting the SDK answer `-32603 Error while executing tool`. The exception is logged as `Mcp tool call failed on backend.` with the tool name, and the agent is asked to check whether a write tool saved the change before repeating it. `MissingRequiredClientCapabilityException` still reaches the SDK, which answers it with `-32021`.

## [12.0.0](https://github.com/anzusystems/common-bundle/compare/11.8.0...12.0.0) (2026-11-10)

### Features
* `AnzuSystems\CommonBundle\Tests\Mcp\AbstractMcpTestCase` with `McpTestClient` and `McpToolResult`: tool tests go over HTTP like the admin API tests, through the token, the input schema of the SDK and `tools/list`, with assertions for the tool errors, warnings and next steps (`assertToolWarning()`, `assertToolNextStep()`, `assertToolArgumentAboveMaximum()` and `assertToolArgumentBelowMinimum()` for a `page` or `limit` the input schema refuses, `assertToolArgumentHasTooManyItems()` and `assertToolArgumentHasTooFewItems()` for a list, `assertToolArgumentIsTooLong()` for a text, with `createTooManyItemsError()`, `createTooFewItemsError()` and `createTooLongError()` for a data provider). See `tests.md`.
* `#[AsMcpTool]` (extends `#[McpTool]`) declares a tool whose request DTO is the input class of its `__invoke()` and whose response is its return class, like a Symfony controller: `__invoke(ListLabelsRequest $request): McpLabelListResponse`. It takes the required `category`, the `permission` of the host the tool needs, `readOnly`, `destructive` (default `true`) and `idempotent`, which become the `ToolAnnotations` with `openWorldHint: false`, an optional `previewOf` and `rateLimiter`, and `descriptionValues`. `__invoke()` takes the input class and then an optional `RequestContext`, only the `RequestContext`, or nothing, and returns a response class or a `CallToolResult`, which is passed through unchanged (one with `isError: true` is logged as an error and does not count as a write).
* `McpToolReferenceHandler` (an SDK `ReferenceHandlerInterface`) deserializes the call arguments into the input class of `__invoke()`, runs the checks, invokes the tool through the SDK handler, serializes the returned object and logs the call. `McpToolReferenceHandlerCompilerPass` puts it into the server around the SDK handler.
* `McpToolSchemaCompilerPass` makes the input schema of an `#[AsMcpTool]` from the `#[Serialize]` properties of the DTO with their types, defaults and the limits of their `Assert` constraints (`McpSchemaFactory`; `Regex` is left out, PCRE is not the dialect of `pattern`), and appends a `Returns:` list of the response fields to the description (`McpOutputDescriptionFactory`). It registers the classes behind a schema as container resources, so a changed DTO rebuilds the container in dev, and adds the write limit of a tool to its description, with the tools that share it.
* `McpDateTimeHandler` reads a `?DateTimeImmutable` of an MCP request (`#[Serialize(handler: McpDateTimeHandler::class)]`) from an ISO 8601 date, optionally with a time (seconds and a fraction optional) and `Z` or an offset (`+HH`, `+HHMM` or `+HH:MM`), reads a value without an offset as UTC and returns it in UTC. A field that ends a period declares `#[Serialize(handler: McpDateTimeHandler::class, type: McpDateTimeHandler::END_OF_DAY)]`, and there a date alone is the end of that day (`23:59:59.999999` UTC), so an inclusive `until` keeps the whole last day; `McpLogSearchRequestTrait::$until` declares it. Relative words (`yesterday`, `+3 days`), an empty text and an impossible date (`2026-02-31`) are refused, though the `DateTimeImmutable` constructor would take them. An unreadable value throws `McpToolArgumentsInputException::createInvalidArgument()`, so the agent gets `Invalid arguments: <field>: …` instead of an internal error; `DateTimeHandler` of serializer-bundle would refuse a date without a time or without an offset.
* `McpSchemaFactory` describes:
  * a `Symfony\Component\Uid\Uuid` (also nullable or in a list) as `{"type": "string", "format": "uuid"}`, so the SDK rejects an invalid UUID with `-32602` before the tool runs;
  * a `DateTimeImmutable` read by `McpDateTimeHandler` (also nullable) as `{"type": "string"}` and appends `McpDateTimeHandler::FORMAT_DESCRIPTION` to its description, which asks the agent for the UTC offset, valid on that day, of the time zone the date is meant in (the instructions of the host say which one) and says that a date alone is the start of that day; a field with `McpDateTimeHandler::END_OF_DAY` also gets `McpDateTimeHandler::END_OF_DAY_DESCRIPTION`, a date alone there is the end of that day;
  * `array<X>` and `array<int, X>` as a list and `array<string, X>` as an object; an `array<int, X>` that is not a `list<X>` and keeps its keys through `RawArrayHandler` as an object too, as the client gets it;
  * a `Collection<int, X>` property or getter (from its `@var` or `@return`, also nullable) as `{"type": "array", "items": <X>}` and a `Collection<string, X>` as `{"type": "object", "additionalProperties": <X>}`, which a response serializes as an object only with `strategy: Serialize::KEYS_VALUES`;
  * a property with a `Compound` constraint by the constraints inside it, and keeps `null` in the enum of a nullable property with `Assert\Choice`;
  * an `Assert\Choice` with `multiple: true` as the enum of the items, and leaves out the enum of one with `match: false`, which the validator checks alone;
  * a promoted constructor property with the default of its parameter, so it is not `required`; an object default (`new ArrayCollection()`) stays out of the schema, which the container could not dump;
  * the private `#[Serialize]` properties of parent classes, like the serializer; a property of the child wins over a private property of a parent with the same serialized name.
* `McpSchemaFactory` fails the container compilation with a `LogicException` naming the member for a bare `array`, for a `Collection` without `Collection<…>` in its `@var` (a getter without it in its `@return`), and naming the class for a property of a class without a `#[Serialize]` member, e.g. `DateTimeImmutable`, for a class that contains itself, e.g. `list<self> $children` (`SELF_CONTAINING_CLASS_MESSAGE`), whose schema would never end, and naming the type for a type it cannot describe, e.g. `int|string` or `object` (`UNDESCRIBABLE_TYPE_MESSAGE`).
* `#[McpField]` describes a property, a getter or a case of a backed enum. A field of a backed enum lists the described cases after its own description and marks the default one with `(default)`. The `descriptionValues` of `#[McpField]` and `#[AsMcpTool]` replace `{{ name }}` placeholders of the description, e.g. with the `NAME` of a tool the text points to, so a renamed tool breaks the build instead of the text; a placeholder without a value or a value without a placeholder throws a `LogicException` when the container is compiled. `requiredBySchema: false` leaves a field the validator requires out of the schema's `required`.
* The `Returns:` list of a tool description names the fields of a keyed collection as `name{}`, puts the fields without a description on one line, and an object whose fields have no description on the line of the object, e.g. `- label (id, name)`.
* MCP write tools, fail-closed: a tool is a read tool only when its `#[McpTool]` declares `annotations: new ToolAnnotations(readOnlyHint: true)` (`#[AsMcpTool(readOnly: true)]`), every other tool is a write tool. `McpToolDefinitionsCompilerPass` collects the tools at compile time from the `#[McpTool]` attribute of every `mcp.tool` service (class level or on the tagged method, as McpBundle reads it; a tool without an explicit `name` gets the name the SDK derives through `ElementMetadataResolver::resolveName()`, the class short name for `__invoke` and the method name otherwise) into the new `McpToolDefinitions`, so the classification works without a built MCP server and a tool name it does not know is a write tool. `McpToolDefinitions` has `getToolNames()` and `getWriteToolNames()` (the tools with a permission, in the order of the tool services), `getToolCategory()` and `getPreviewToolName()` (`null` for a write tool without a preview); categories come in the order of their first tool.
* MCP tool scope: `McpToolAccessChecker` asks an optional `McpToolScopeProviderInterface` service for a `McpToolScope` with the read and write tools of the request (`anzusystems/auth-bundle` provides one from the personal access token). `isToolGranted()` grants a write tool only when its permission is granted and the scope lists it, and a read tool only when the scope does not leave it out, so `tools/list` hides the tool and `tools/call` denies it otherwise; without the service or with an empty `new McpToolScope()` read tools are not narrowed and write tools are denied. The checker also has `isToolGrantedWithoutWriteScope()` (the read scope and the permission of a tool, and for a preview the whole grant of its write tool), `isWriteGranted()`, `isWriteTool()`, and `getPermittedToolNames()` with the tools whose permission the current user holds.
* `McpToolReferenceHandler` answers a `tools/call` of a write tool whose permission is granted but that is not in the write tools of the scope with `Access denied — the write tool "<tool>" is not granted to this token. Create a new personal access token with this write tool.`
* In read-only mode (`AnzuApp::isReadOnlyMode()`) `McpToolReferenceHandler` refuses every write tool with a tool error asking to retry later before its callback runs, so a host write tool needs no `throwOnReadOnlyMode()` of its own.
* An HTTP request (one JSON-RPC batch) carries at most one successful write: once the callback of a write tool returned without an exception, `McpWriteToolGuard` marks the main request and refuses every further write tool call of that request with `A write tool already ran in this request — send the call of "<tool>" in a separate request.` before the callback runs. The guard does not depend on audit resources, and a refused call leaves the audit state of the request untouched. Without a main request there is no guard.
* Successful write tool calls reach the audit log: `McpController` still excludes every MCP request, `McpToolReferenceHandler` includes the main request through the new `AuditLogResourceHelper::includeInAuditLogs()` right before a write tool callback runs and excludes it again when the call fails, so a tool that excludes the request in its callback (e.g. one returning a secret) stays excluded. A write tool registers the entity it wrote through the new `McpAuditLogAwareTrait`; a failed write call excludes the request again only when no written resource is recorded on it yet (new `AuditLogResourceHelper::hasResourceId()`). Read tool calls and requests without a successful write stay excluded.
* `#[AsMcpTool(previewOf: CreateNoteTool::NAME)]` declares a read tool that previews a write tool: `McpToolAccessChecker` grants it exactly when it grants the write tool. A preview has no permission of its own, so the tool lists of `McpToolDefinitions` and `McpToolAccessChecker` never contain it and a token never names it; as a read tool it skips the write grant, read-only mode, the one write per request and the audit log.
* A write tool whose preview is writable runs only with the `previewHash` its preview returns right now, for every client. A preview that is not writable returns no hash, and the write tool then runs without the hash check, the confirmation and the write limit, so it checks again the rule that made its preview not writable. `McpToolReferenceHandler` signs the preview (`McpPreviewHashFactory`: the hash covers the serialized decorator of the current state without `id`, `adminUrl`, `createdAt` and `modifiedAt`) and compares it before the write; an `OptimisticLockException` of a write tool answers `McpWriteRejectedException::createPreviewStale()` as well. `McpWritePreviewInterface`, `McpConfirmationMessage`, `McpPreviewHashAwareInterface` and `McpPreviewHashTrait` come with it (moved from the host); the trait leaves `previewHash` out of the schema's `required`, so a write without it is answered by the validator with the name of the preview tool.
* `McpToolDefinitionsCompilerPass` fails the container compilation with a `McpConfigurationException` when the input class of a write tool adds a `#[Serialize]` field other than `previewHash` to the input class of its preview. The `previewHash` covers every field, so the hash of a preview call could never match.
* A write tool whose preview has no current state, such as `create_note`, takes one `previewHash` once per user in 5 minutes (`McpPreviewHashReservation`, in the pool of `mcp.rate_limiter.cache_pool`): a client that retries after a timeout gets a tool error instead of a duplicate record, and the retry takes no token of the write limit. The same user cannot create two identical records in that time. A write refused by the write limit and a failed write release the hash. A failed write that recorded its audit resource keeps it, because the record exists, and so does a response that cannot be serialized after the write.
* `#[AsMcpTool(rateLimiter: …)]` names a limiter of `framework.rate_limiter` that takes one token per write that passed its preview (`McpWriteRateLimiter`, `McpWriteRejectedException::createRateLimitExceeded()`). A limiter that `framework.rate_limiter` does not declare, or a `rateLimiter` on a read tool, fails the container compilation with a `McpConfigurationException`.
* An MCP write tool asks the user to confirm through stateless elicitation when the client declares form elicitation on revision 2026-07-28: `McpToolReferenceHandler` runs its preview and returns `input_required` with the key `confirm_<previewHash>` only when the `previewHash` matches; `accept` with `confirm: true` writes, any other answer is a tool error and nothing is asked again. Other clients stay on the preview. `mcp.confirmation_fallback_locale` (default `null`) is the language of the confirmation for a user without `AnzuUser::getLocale()`; `null` uses the default locale of the translator.
* `McpToolDefinitionsCompilerPass` fails the container compilation with a `McpConfigurationException` when a tool name does not pass the SDK `NameValidator` (1 to 64 letters, digits, dots, underscores, hyphens or slashes; the SDK itself only logs a warning), a category is not camelCase (`^[a-z][a-zA-Z0-9]*$`), an `#[AsMcpTool]` has neither a permission nor `previewOf`, `previewOf` names an unknown tool or one that is not a write tool declared by `#[AsMcpTool]`, a preview is not `readOnly`, has its own permission or is in another category than its write tool, a write tool has no preview or more than one, a preview response does not implement `McpWritePreviewInterface`, or a write input does not extend the preview input and implement `McpPreviewHashAwareInterface`. `McpToolSchemaCompilerPass` fails it for an `__invoke()` signature it cannot call, and `McpToolReferenceHandlerCompilerPass` for any MCP App tool template of the server.
* The bundle log tools are in the category `AsMcpTool::CATEGORY_DIAGNOSTICS` (`diagnostics`) and take their permission from the new required `mcp.log_tools_permission`.
* `mcp.instructions_file`: a Markdown file that `McpCompilerPass` reads into the instructions of the server, registered as a container resource.
* `McpToolInputException` (an argument the client can correct) and `McpToolCallRejectedException` (a call a guard refused) are abstract with a protected constructor: a host adds a subclass with static `create*()` methods and the handler turns it into a tool error with its message. The bundle has `McpToolArgumentsInputException` (an unknown argument, a violation of the request DTO), `McpToolAccessRejectedException`, `McpWriteRejectedException` and `McpDeleteRejectedException`.
* `McpToolReferenceHandler` answers a `ValidationException` thrown by a tool callback (e.g. by the anzu `Validator` in a host facade) with an `Invalid arguments: <field>: <message> …` tool error listing every field error; it is logged to the `mcp` channel and `mcpLogs` with the error text and takes precedence over `tool_error_exceptions`.
* `McpToolReferenceHandler` calls the host service `McpInputEnricherInterface` for the input of every call before the tool runs, so an empty label filter can be narrowed to what the user may read. A tool that takes an input naming what it reads checks it itself with `denyAccessUnlessGranted()` on the first line of `__invoke()`.
* `McpDeleteGuard` decides whether an entity may be deleted through MCP: it was created at most `McpDeleteGuard::MAX_AGE_DAYS` (7) days before `AnzuApp::date()`, by the current user (an entity without an author is refused), and nothing uses it. `resolveRefusals()` returns every failed condition as one sentence (`TOO_OLD_MESSAGE`, `NOT_CREATOR_MESSAGE`, `IN_USE_MESSAGE`) for a preview, and `assertDeletable()` throws `McpDeleteRejectedException` listing them all. The guard does not check the delete permission; the host tool does.
* `McpDeleteDependencyProviderInterface`: a host reports what uses an entity of the class it names with `#[AsTaggedItem(index: Note::class)]`, as short English descriptions from `provideDependencies()` (empty when nothing does). With the `mcp` section the bundle tags every autoconfigured implementation with `AnzuSystemsCommonBundle::TAG_MCP_DELETE_DEPENDENCY_PROVIDER` and gives them to `McpDeleteGuard` keyed by the entity class, which it reads from the parent class of a Doctrine proxy (`getReference()` without native lazy objects); an entity without a provider throws a `LogicException`, never "no dependencies".
* `#[McpExistingId(entity: Label::class, resolverTool: ListLabelsTool::NAME)]` checks that an `int` or a `list<int>` property of a tool request holds ids of existing rows of the entity, with one query through `AnzuRepositoryInterface::findExistingIds()` of the entity's repository; `null` and `[]` pass without a query. An unknown id fails with `Unknown id "5" — no such record exists. Resolve it via list_labels instead of guessing the id.`, unknown ids of a list with one violation `Unknown ids "5", "7" — no such records exist. Resolve them via list_labels instead of guessing the ids.` `AnzuUser::class` as the entity means the user entity of the host (`settings.user_entity_class`), as in `EntityExists`. An entity whose repository does not implement `AnzuRepositoryInterface` throws a `LogicException`.
* `UuidArrayHandler` serializer handler for a `list<Uuid>` property (`#[Serialize(handler: UuidArrayHandler::class)]`): the serializer-bundle `ObjectHandler` builds the items of a typed array only as objects from arrays, so it cannot turn a list of UUID strings into `Uuid` objects. An item goes through `UuidHandler` and reads like a single `Uuid` field: `''` and the nil UUID give `NilUuid`, the max UUID gives `MaxUuid`, and every form of `Uuid::fromString()` passes, base58 and base32 too. A value it does not read fails the deserialization with the class and the property in the message, and so does a `null` item.
* `McpPageResponseTrait`: `page` and `limit` of a list response, from the `McpPageWindow` of the abstract `getPageWindow()`. `McpPageRequestTrait`: the `page` of a list request, from `McpPageWindow::PAGE_MIN` (the default) to `PAGE_MAX`.
* Keyset pagination in `AnzuSystems\CommonBundle\Pagination\Keyset`, also without the `mcp` section: `KeysetPaginator::paginate(queryBuilder, entityClass, KeysetOrder, equalities, cursor, limit)` adds `alias.field = :keyset0` for every equality that is not `null`, orders by the fields of `KeysetOrder` in one direction (the last one unique), continues after the cursor with `(a < :cursor0 OR (a = :cursor0 AND b < :cursor1))` (`>` ascending), fetches `limit + 1` rows and returns a `KeysetPage` with `items`, `nextCursor` and `map()`. An order field that is not a mapped, non-nullable field of a type in `KeysetCursorCodec::FIELD_TYPES`, or a last field that is neither the single-column identifier nor `unique` in `#[ORM\Column]`, throws a `LogicException` before the query runs. It forces the index through `IndexHintWalker`: `KeysetIndexResolver` takes the first named index (or `PRIMARY`) of `IndexHintWalker::resolveMappedIndexes()` that starts with the equality columns in any order followed by the order columns, where a trailing single-column primary key may be left out; with class table inheritance it reads every table of the hierarchy and takes an index only from the table that holds all fields (the primary key is in the table of the root entity), and fields on more than one table throw a `LogicException`, because no index spans two tables. Without one `paginate()` throws a `LogicException` that names the `#[ORM\Index]` to add and the entity class whose table holds the fields, the parent class for fields of the parent table; when the index it would take has a name mapped on two tables of the hierarchy, it throws the `LogicException` of `IndexHintWalker`. Conditions the caller adds to the query builder are not checked. `KeysetCursorCodec` writes the cursor as base64url JSON with a fingerprint of the query and the order values (dates in UTC with microseconds) and throws `InvalidCursorException` for a cursor the list did not return for the same query, so a cursor of another filter, order or direction is refused instead of skipping rows. Every value bound to the query builder must therefore be the same on every page: a value that changes by itself, such as the current time as a default `until`, makes every `nextCursor` fail with `InvalidCursorException`. See `pagination.md`.
* Cursor pagination for MCP list tools: `McpCursorRequestTrait` (`cursor`) and `McpCursorResponseTrait` (`nextCursor` from the `KeysetPage` of the abstract `getCursorPage()`). `McpToolErrorResolver` answers an `InvalidCursorException` with `Invalid arguments: cursor: …` and the message of the exception (`InvalidCursorException::MESSAGE`). The description of `cursor` asks to keep the other arguments unchanged. See *Pagination* in `mcp.md`.
* `McpNotes`, `McpWarningsTrait` and `McpNextStepsTrait`: a response gives advice in `warnings` (how the result is incomplete or adjusted) and `nextSteps` (what to do next), only in the fields it can fill, built by `getWarnings()` and `getNextSteps()` with `McpNotes::addIf()` from texts in named methods.
* The call log (`mcpLogs`, `mcp` channel) has the `client` name, and the round that only asks for a confirmation is logged to the channel alone.
* MCP host guard: with the `mcp` section enabled, `McpHostRouteListener` answers 404 to a main request on a host of `mcp.allowed_hosts` or on a pod with the new `mcp.pod: true` (default `false`) unless its route has the `McpHostRouteListener::ALLOWED_ON_MCP_HOST` default. `McpHostChecker::isMcpHost(request)` decides the host; it trims and lowercases `mcp.allowed_hosts` and leaves out empty values, and `McpController` reads the hosts from it.
* `AnzuSystemsCommonExtension::USER_ENTITY_CLASS_PARAM` names the container parameter `anzu_systems_common.user_entity_class`.
* ECS fixer `PromotedPropertyAttributeSpacingFixer` (`AnzuSystems/promoted_property_attribute_spacing`): in a multi-line constructor where a promoted parameter has an attribute, a parameter with an attribute or a comment above it is set off by one blank line, other parameters follow each other without one, and no blank line follows `(` or precedes `)`; register it in the host `ecs.php`.
* PHPStan rule `McpToolInputPermissionRule` (`anzu.mcp.toolInputPermission`): an `#[AsMcpTool]` whose request implements an interface of the parameter `anzuMcpToolInputPermission.inputPermissions` must call `denyAccessUnlessGranted()` with the permission of that interface on the request before any other statement. The map is empty by default.
* PHPStan rule `NamedArgumentsRule` (`anzu.namedArguments`): in the namespaces of the parameter `anzuNamedArguments.classNamespaces` it reports a call with more than two arguments that are not all named. A call with a value for a variadic parameter, a spread or no known signature is left alone. The list is empty by default, so the rule does nothing until a host fills it.
* PHPStan rules `McpObjectArrayRule` and `McpTraitObjectArrayRule` (`anzu.mcp.objectArray`): in the MCP classes and traits of a host they report method parameters, return types and properties, `#[Serialize]` ones included, that hold an array of the host's objects and ask for a `Collection` instead; enums and objects outside the host namespace (`Uuid`, `DateTimeImmutable`) are allowed. Include `vendor/anzusystems/common-bundle/src/PHPStan/rules.neon` in the host `phpstan.neon` and set `anzuMcpObjectArray.classNamespaces` (e.g. `App\Domain\*\Mcp`, `App\Mcp`) and `anzuMcpObjectArray.objectNamespace` (e.g. `App`), where `*` is one namespace segment; without them the rules check nothing.
* `CollectionHelper::traversableToUniqueIds()` takes the same arguments as `traversableToIds()` and returns each id once, in the order of its first occurrence, as a list.
* `#[AsMcpTool(explicitGrant: true)]` declares a read tool that a token gets only by name: `McpToolAccessChecker` leaves it out of `readToolNames: null` and out of a request without a scope, so it is never part of "every read tool". `McpToolDefinition::$explicitGrant` carries the flag for the host.
* `#[AsMcpPrompt(name: …, description: …, tools: [ListLabelsTool::NAME, …])]` (extends `#[McpPrompt]`) names the tools a prompt leads the agent to call. `FilterPromptsListRequestHandler` hides a prompt from `prompts/list` and `RejectUngrantedPromptRequestHandler` answers its `prompts/get` and `completion/complete` with `-32602` and `Access denied — the current MCP user is not allowed to use every tool of the prompt "<prompt>".` unless `McpToolAccessChecker::isToolGranted()` holds for each of its tools (`McpPromptAccessChecker`); `tools` has no default, and a prompt without tools (`tools: []`) is seen by everyone. `McpPromptDefinitionsCompilerPass` collects the tools into `McpPromptDefinitions` and fails the container compilation with a `McpConfigurationException` for a tool the server does not have and for a prompt name that two prompts use. Each parameter of its `__invoke()` except a `RequestContext` or `ClientGateway`, which the SDK injects, is an argument described by `#[McpField]` (now also `TARGET_PARAMETER`) instead of a `@param` tag: `McpPromptLoaderCompilerPass` replaces its `addPrompt` call with `McpPromptLoader`, which registers the prompt with these arguments (`required` unless optional or with a default), and a parameter without `#[McpField]` fails the container compilation.
* `McpPromptMessageTrait::createUserMessage()` renders the text of an `#[AsMcpPrompt]`: `{{ <tool name> }}` becomes the name of a tool from its `tools` and `{{ <argument> }}` the value of an argument, in one pass. A placeholder outside both throws a `McpConfigurationException`, and a tool or argument the text does not use a `LogicException`, so the tools in the text and in `tools` cannot drift apart. `McpField::PLACEHOLDER_PATTERN` is public and takes every character the SDK allows in a tool name (letters, digits, `_`, `.`, `/`, `-`).

### Changes
* BC change: the bundle requires PHP 8.5.
* BC change: the bundle requires `anzusystems/serializer-bundle` `^7.1`, which refuses input that does not fit the type and no longer requires `doctrine/common`. See `UPGRADE-7.0.md` and `UPGRADE-7.1.md` of that bundle: an application that uses `Doctrine\Common\Util\ClassUtils` and got `doctrine/common` only through these bundles must replace it.
* BC change: the `mcp` config section requires `symfony/mcp-bundle` `^0.15` with `mcp/sdk` `^0.9`, which fixes the advisory `PKSA-s52d-n7sx-trsg` of `mcp/sdk` 0.8; the `conflict` moves to `<0.15`. `#[CompletionProvider]` no longer has `providerClass` (use `provider:`), and the schema errors the SDK answers are worded differently, so `AbstractMcpTestCase` builds the new texts. See the `mcp/sdk` 0.9 changelog for the other BC changes.
* `EntityClassHelper::getRealClass()` gives the class of an entity, also of a Doctrine proxy; `UniqueEntityValidator` uses it instead of `ClassUtils`, so the bundle no longer needs `doctrine/common`.
* BC change: the deprecated `ApiFilterParamConverter`, `EnumParamConverter` and `ValueObjectParamConverter` and the support of `sensio/framework-extra-bundle` are gone. Use `ApiFilterParamValueResolver`, `ValueObjectValueResolver` and the `BackedEnumValueResolver` of Symfony.
* BC change: `AnzuRepositoryInterface` declares `findExistingIds()`. A repository that extends `AbstractAnzuRepository` has it, any other implementation of the interface adds it.
* BC change: `mcp.tool_permissions` is removed. An `#[AsMcpTool]` takes its `permission` instead, and the bundle log tools take theirs from the new required `mcp.log_tools_permission`.
* BC change (security): a host MCP tool declared by a plain `#[McpTool]` has no permission now that `mcp.tool_permissions` is removed, so it is hidden from `tools/list` and denied on `tools/call` whatever its `readOnlyHint`, and the container still compiles. Move every host tool to `#[AsMcpTool]` with a `category` before upgrading. An MCP App tool template fails the container compilation with a `McpConfigurationException` (`createAppToolTemplate()`): the template needs an array, which neither an `#[AsMcpTool]` nor a denied plain `#[McpTool]` returns, so remove it before upgrading. A tool without `readOnlyHint: true` is a write tool, denied on `tools/call` unless the tool scope of the request lists it, and refused in read-only mode; the bundle log tools (`search_app_logs`, `search_audit_logs`, `get_logs_by_context`) declare `ToolAnnotations(readOnlyHint: true, openWorldHint: false)`.
* BC change: a prompt of the server declared by the plain SDK `#[McpPrompt]` fails the container compilation with a `McpConfigurationException` in `McpPromptLoaderCompilerPass`, because it names no tools and every token would see it. Declare every prompt with `#[AsMcpPrompt(tools: […])]` before upgrading.
* BC change: `McpToolDefinitionsCompilerPass` fails the container compilation when one MCP tool name is registered by more than one tool (two `#[McpTool]` classes or methods resolving to the same name — the SDK registry keeps only the last one). Rename one of the tools before upgrading.
* BC change: `McpToolExecutor` is removed and a tool is a plain invokable service declared by `#[AsMcpTool]` (see Features). `McpToolExecutor::ERROR_KEY` is now `McpToolReferenceHandler::ERROR_KEY`, `WARNINGS_KEY` is removed, and the `tool_error_exceptions` map is read by the new `McpToolErrorResolver`. Apart from the changes listed below, the error texts, the order of the checks, the audit log handling and the call logs stay as they were.
* BC change: with the `mcp` section enabled, a route without the `McpHostRouteListener::ALLOWED_ON_MCP_HOST` default answers 404 on a host of `mcp.allowed_hosts`, and on every host of a pod with `mcp.pod: true`. That includes the MCP route itself and the health check. Add `->defaults([McpHostRouteListener::ALLOWED_ON_MCP_HOST => true])` to the import of the MCP route and to the route of the health check that a probe calls on those hosts and pods. See *MCP host and pod* in `mcp.md`.
* BC change: `McpToolAccessChecker` takes `McpToolDefinitions` and an optional `McpToolScopeProviderInterface` instead of the map of tool permissions.
* BC change: `McpToolInputException` is abstract with a protected constructor instead of a final class a host throws with any message; a host adds a subclass with static `create*()` methods (see Features).
* BC change: `McpPageWindowResolver` is removed and `McpPageWindow` takes only `page` and `limit`, with `$offset` as a virtual property instead of `getOffset()`. A request declares the range of both with `Assert\Range` (`McpPageWindow::PAGE_MIN`, `PAGE_MAX`, `LIMIT_MIN` and the maximum of the tool), so the input schema refuses a page or limit outside it instead of the tool reducing it with a warning. The log tools refuse a `limit` above 50 the same way.
* BC change: `level` of `search_app_logs` is an enum of the upper-case level names instead of a case-insensitive string, and `SearchAppLogsRequest::$level` is a `?LogLevel` of `anzusystems/contracts` instead of `?string`.
* BC change: `McpDateWindowResolver::resolveArticleWindow()` is now `resolveDateRange()`. It and `resolveLogWindow()` take `?DateTimeImmutable` instead of strings, and `parseDateTime()` and `ensureNotInverted()` are removed: a request reads its dates with `McpDateTimeHandler` and refuses an inverted window with `Assert\GreaterThanOrEqual(propertyPath: …, message: McpDateWindowResolver::NOT_BEFORE_FROM_MESSAGE)`.
* `McpDateWindowResolver::resolveLogWindow()` counts the default `from` (1 day before) and the 31-day cap from the earlier of `until` and now, so a log search with an `until` in the future no longer returns an empty list.
* BC change: `from` and `until` of `SearchAppLogsRequest` and `SearchAuditLogsRequest` (`McpLogSearchRequestTrait`) are `?DateTimeImmutable` instead of `?string`. They refuse values the `DateTimeImmutable` constructor took before: relative words (`yesterday`, `+3 days`), an empty text, a space instead of `T` and an impossible date (`2026-02-31`). An unreadable date is answered with `Invalid arguments: from: "<value>" is not an ISO 8601 date-time, e.g. "2026-07-09T06:00:00+02:00".`, an `until` before `from` with `Invalid arguments: until: This value must not be before from.` and a `from` in the future with `Invalid arguments: from: This value must not be in the future.`.
* BC change: `McpLogSearchResult` and `McpLogsByContextResult` hold collections of decorators (`McpAuditLogDecorator`, `McpAppLogDecorator`, `McpToolCallLogDecorator`) instead of arrays; `McpLogFinder::FIELD_TRUNCATE_LENGTH` and `TRUNCATED_SUFFIX` move to `AbstractMcpLogDecorator`, and `McpLogFinder::LIMIT_MIN_MESSAGE` is removed in favour of the generic validator message.
* BC change: `SearchAppLogsRequest`, `SearchAuditLogsRequest` and `GetLogsByContextRequest` are plain classes with public properties and defaults instead of readonly constructor promotion, and the MCP log responses (`McpAppLogSearchResponse`, `McpAuditLogSearchResponse`, `McpLogsByContextResponse`) expose their fields as virtual properties instead of getters.
* BC change: `search_app_logs`, `search_audit_logs` and `get_logs_by_context` no longer return `hint`, the descriptions of the tools say the same.
* Log tools return null instead of `''` and `0` for a value the record does not have or stores empty, `get_logs_by_context` returns the `client` of a tool call, and the output schema lists the fields of a record. Every field the log tools cut says so in its description (`AbstractMcpLogDecorator::TRUNCATED_DESCRIPTION`).
* `StrictToolArgumentsRequestHandler` lists the allowed arguments only for a tool the user may call, so a caller without the tool no longer learns them, and its rejection reaches `mcpLogs` with the known arguments and the unknown ones by name in the error.
* The tool error for an `AccessDeniedException` thrown by a tool callback reads `Access denied — the current MCP user is not allowed to access the requested resource.` instead of `… not allowed to use the requested filters.`, so it fits write tools too.
* MCP dates are read in UTC, and a value without an offset is read as UTC. A host that binds the window to a Doctrine datetime column dropped the offset and shifted the window by it.
* `McpCompilerPass` sets explicit server capabilities without `listChanged` and `subscribe`, a subscription lifetime of 1 ms and no input required shim.
* MCP tool results carry compact JSON in their text content instead of the pretty-printed JSON of the SDK formatter, which costs a client about a third fewer tokens.
* `BsonConverter` writes through the `PropertyAccessor` of serializer-bundle, so a Mongo document can use public, `private(set)` and other properties without a setter method.
* BC change: `ForceIndexWalker` is replaced by `IndexHintWalker`, which forces an index with the MySQL optimizer hint `/*+ INDEX(<table alias> <index>) */` after `SELECT` instead of `FORCE INDEX (<index>)`, which MySQL is going to deprecate. The hints `HINT_FORCE_INDEX_FOR_FROM` (an index name) and `HINT_FORCE_INDEX_FOR_JOIN` (indexes by table name) are replaced by one `IndexHintWalker::HINT_INDEX` with the index by DQL alias, and `IndexHintWalker::hint($query, ['note' => Note::IDX_LABEL_CREATED_AT])` sets the walker and the hint on a `Query` or `QueryBuilder`. Replace `->setHint(Query::HINT_CUSTOM_OUTPUT_WALKER, ForceIndexWalker::class)->setHint(ForceIndexWalker::HINT_FORCE_INDEX_FOR_FROM, $index)` with `IndexHintWalker::hint($query, [<root alias> => $index])`, and a join hint `[<table> => $index]` with the alias of the joined entity. For class table inheritance the index goes to the table of the hierarchy that maps it, `PRIMARY` to the table of the root entity, and a hint naming an index name mapped on two tables of the hierarchy throws a `LogicException`; other indexes of that hierarchy can still be forced. `IndexHintWalker::resolveMappedIndexes()` lists every table that maps a name (`MappedIndex` by table), and `resolveUnambiguousIndex()` throws for a name on more than one. An unknown alias, or an index that is not mapped on any table of the alias (`#[ORM\Index]`, `#[ORM\UniqueConstraint]` or `PRIMARY`), throws a `LogicException` when the SQL is built, because MySQL only warns about a hint naming an unknown index; an index that is mapped but missing in the database is only a MySQL warning, where `FORCE INDEX` failed with `1176 Key … doesn't exist`.
* `Job::$scheduledAt` declares its default as `new CurrentTimestamp()`. The schema stays the same, no migration is needed.
* `doctrine/dbal` needs `^4.4` and `doctrine/orm` needs `^3.3`, for `CurrentTimestamp` and `SqlOutputWalker`.
* New dependencies `symfony/filesystem` (`^7.1|^8.0`) and `symfony/translation-contracts` (`^3`).
* Static analysis runs on PHPStan level 5 (`phpstan.neon`, `bin/phpstan`, the CI step) instead of Psalm; `psalm.xml` and `bin/psalm` are removed.
* `BaseUserDto` and `AbstractCsvRowAccessor` declare `@phpstan-consistent-constructor`, so PHPStan in a host checks that their subclasses keep a constructor `new static()` can call.

## [11.8.0](https://github.com/anzusystems/common-bundle/compare/11.7.0...11.8.0) (2026-10-13)

### Features
* `ResourceLocker::lock()` takes an optional `ttl` in seconds (default `ResourceLocker::DEFAULT_TTL`, the 60 seconds used so far), so a lock can cover work that runs longer than a minute.

## [11.7.0](https://github.com/anzusystems/common-bundle/compare/11.6.0...11.7.0) (2026-10-01)

### Features
* `CsvHelper::getCsv()` takes `separator`, `enclosure` and `escape` (defaults `,`, `"` and `\`, the parsing so far) and passes them to `SplFileObject::setCsvControl()`, so a `;`-separated file can be read through the helper. Pass `escape: ''` for files that only double their quotes (RFC 4180, Excel, Python `csv`).
* `AbstractCsvRowAccessor::getMissingHeaders()` lists the `HEADERS` the file does not have, so a caller can reject a file instead of failing on the first `get()`, and `isEmpty()` tells a blank line (read by `SplFileObject` as `[null]`, including the one after the last line break) from an invalid row.

### Changes
* `CsvHelper::getCsv()` (and `writeCsv()` / `appendCsv()` through it) no longer triggers the PHP 8.4 deprecation `SplFileObject::setCsvControl(): the $escape parameter must be provided` on every call.
* `AbstractCsvRowAccessor::setHeader()` skips a UTF-8 BOM before it parses the header, so the first column of a file exported with a BOM is matched, quoted or not; it used to stay unmapped and `get()` failed on an undefined index.

## [11.6.0](https://github.com/anzusystems/common-bundle/compare/11.5.0...11.6.0) (2026-09-16)

### Changes
* BC change (security): reading journal and audit logs through the log API (`getJournalLogs`, `getOneJournalLog`, `getAuditLogs`, `getOneAuditLog`) requires the new `logs.read_role`, `ROLE_SUPER_ADMIN` by default. Access was until now decided by host routing and firewall alone, so set `read_role` to a role or permission your current log consumers already hold to keep them working. Creating custom logs stays unrestricted. With MCP enabled, map `search_audit_logs`, `search_app_logs` and `get_logs_by_context` in `mcp.tool_permissions` to the same role.

## [11.5.0](https://github.com/anzusystems/common-bundle/compare/11.4.2...11.5.0) (2026-09-09)

### Requirements
* Requires `symfony/mcp-bundle` `^0.13` (with `mcp/sdk` `^0.8.1`); the `conflict` moved from `>=0.12` to `<0.13`. The host must migrate `config/packages/mcp.php` to the `servers:` shape — `app`/`version` become `servers.<name>.{name,version}`, `client_transports` becomes `transports`, and `discovery.scan_dirs` is replaced by `registry.tools` patterns (file-based discovery is gone: a tool needs the `mcp.tool` tag **and** a matching pattern). The new `mcp.server_name` option must name the same server key, because the bundle attaches its controller, its own tools and the session store to it. Session keys are now prefixed `mcp-<server_name>-`, so sessions open across the deploy are dropped and clients re-initialize.
* An enabled `mcp` section requires a non-empty `mcp.tool_permissions` map (tool name → host permission name), otherwise the container fails at compile time like an empty `allowed_hosts` — a tool that is not mapped is hidden from `tools/list` and denied on `tools/call`, there is no implicit access.

### Features
* Per-tool MCP permissions: `mcp.tool_permissions` maps every tool name to an existing host permission, resolved by `McpToolAccessChecker` through the host's standard permission model (`Security::isGranted()` → the host voters, super admin bypass). `McpToolExecutor::execute()` answers an unauthorized `tools/call` with a tool error result logged into `mcpLogs` before the tool callback runs, `FilterToolsListRequestHandler` hides unauthorized tools from `tools/list` (the filter runs after registry pagination, so a page may come back with fewer tools while `nextCursor` is still set).
* `McpRateLimiter` applies an elevated limit by role: new `mcp.rate_limiter.elevated_role` + `mcp.rate_limiter.elevated_limit` options replace the configured `limit` for users granted the role (`Security::isGranted()`, so role hierarchy applies); a `null` or non-positive `elevated_limit`, or an unset role, keeps the default, and the configured `interval` applies to every bucket.
* MCP date windows report their own truncation: `McpDateWindow` carries `truncated`, set by `McpDateWindowResolver` when the requested range was cut down to the 31-day cap (article window: `until` pulled back to `from + 31 days` or, with no `publishedUntil`, back from now; log window: `from` pushed forward to `until - 31 days`). `search_app_logs` and `search_audit_logs` now echo the effective `from`/`until` and a `warnings` list (always present, `[]` when nothing was shortened) reporting a shortened window or a result that was actually cut off — `McpLogFinder` fetches one row beyond the effective limit to tell real truncation from a clamped `limit` argument — so a partial result can no longer be read as a complete one.
* MCP pagination reports its own clamping: new `McpPageWindowResolver` + `McpPageWindow` (page capped at `PAGE_MAX` 200, limit at the caller's maximum) give host tools one place to clamp page and limit, exposing `isClamped()`, `getOffset()`, `getReachableRows()` and the ready-made `getClampWarning()` text. New `McpToolExecutor::WARNINGS_KEY` (`warnings`, a `list<string>`) is the one convention for reporting a narrowed result, for bundle and host tools alike.
* `McpToolExecutor::execute(string $toolName, ?object $request, Closure $callback)` validates the request object with the Symfony validator (violations answer the call with `Invalid arguments: <propertyPath>: <message> …` before the callback runs), serializes an object callback result with the anzu serializer and logs the serialized request as `params`. The bundle log tools follow that shape: `SearchAppLogsRequest`, `SearchAuditLogsRequest`, `GetLogsByContextRequest` (`#[Serialize]` + `#[Assert]`, `limit` must be at least 1), `McpLogSearchResult` / `McpLogsByContextResult` as pure results and `McpAppLogSearchResponse`, `McpAuditLogSearchResponse`, `McpLogsByContextResponse` owning the JSON shape, hints and warning texts. New `RawArrayHandler` serializer handler passes already-serialized arrays through untouched (`#[Serialize(handler: RawArrayHandler::class)]`); it is a generic sibling of `ArrayStringHandler` and is expected to move to `anzusystems/serializer-bundle` later.

### Changes
* MCP integration follows the McpBundle 0.13 per-server container layout: `McpController` is aliased to `mcp.server.<server_name>.controller`, the tool-list and strict-arguments handlers take `mcp.server.<server_name>.registry`, and the pagination limit of the tool-list filter is read from that server's `pagination_limit` instead of the removed `mcp.pagination_limit` parameter. The controller builds its middleware through the McpBundle `MiddlewareFactory` rather than its own list — SDK 0.8 applies `ProtocolVersionMiddleware` to handshake-era traffic itself, and a custom list carrying it rejects every modern-era (2026-07-28) request.
* The `cache.mcp.sessions` definition is gone: `mcp.session.cache_pool` is wrapped in a `Psr16Cache` and prepended as the McpBundle session store of the configured server, so a custom McpBundle session pool no longer silently wins.
* MCP tool errors are reported as protocol errors: `McpToolExecutor::execute()` and `StrictToolArgumentsRequestHandler` now answer a denied, invalid or failed call with a `CallToolResult` carrying `isError: true` (the `{"error": …}` payload stays available as `structuredContent`), so a client no longer records a failed tool call as a successful one.
* The MCP rate limit is charged per JSON-RPC message instead of per HTTP request: `McpController` counts the messages of a batch body and `McpRateLimiter::checkRateLimit(int $messages = 1)` consumes that many tokens (clamped at the bucket size). A single request could otherwise carry up to `MessageFactory::DEFAULT_MAX_BATCH_SIZE` (100) tool calls for one token.
* The MCP sliding window is consumed under a lock: `McpRateLimiter` takes a `LockFactory` (a Redis one over `settings.app_redis` by default, or the service named by the new `mcp.rate_limiter.lock_factory` option), so parallel requests of one user — across pods, since the limiter storage is shared — can no longer both pass on the same pre-consume state.
* Log search queries (`JournalLogRepository::findLatest()`, `AuditLogRepository::findLatest()`, `findLatestByContextId()`, `McpLogRepository::findLatestByContextId()`) are bounded and sorted by the built-in `_id` index instead of the unindexed `datetime` sort and re-sorted by `datetime` afterwards; new `MongoHelper` with `minObjectIdFor()` / `maxObjectIdFor()` / `sortNewestFirst()` and `FIELD_ID` / `SORT_DESC` constants derives the bounds. See the "Log query bounds" section of `src/Resources/doc/mcp.md` for the slack assumptions.
* BC change: `McpToolExecutor` requires `McpToolAccessChecker`, `ValidatorInterface` and `Serializer`, `execute()` takes a `?object $request` instead of a params array and returns a `CallToolResult` instead of an array (tools declaring `: array` must be retyped); `McpRateLimiter` takes the configured `limit`, `interval` and the rate limiter `StorageInterface` directly instead of a `RateLimiterFactory` (the `anzu_systems_common.mcp.rate_limiter_factory` service is gone); `McpLogFinder` requires `McpContextIdResolver`, `findAppLogs()` / `findAuditLogs()` take the request objects and return a `McpLogSearchResult` (rows plus the resolved `McpDateWindow`, the effective limit and `hasMore`), `findLogsByContext()` replaces `findAppLogsByContextId()` / `findAuditLogsByContextId()` / `findMcpLogsByContextId()` and `McpAuditLogFilter` is gone; the log tools no longer take `McpContextIdResolver`.

## [11.4.2](https://github.com/anzusystems/common-bundle/compare/11.4.1...11.4.2) (2026-09-02)

### Changes
* `CurrentAnzuUserProvider` implements `ResetInterface` and its service carries the `kernel.reset` tag, so the memoized current user is dropped whenever the kernel resets its services (between requests of one process, between tests that keep one kernel per class). Subclasses inherit it; an application service definition with autoconfiguration picks the tag up automatically.

## [11.4.1](https://github.com/anzusystems/common-bundle/compare/11.4.0...11.4.1) (2026-08-17)

### Changes
* `symfony/mcp-bundle` requirement raised from `^0.10` to `^0.11` (the `suggest` entry accepts `^0.10|^0.11`); the `conflict` moves to `>=0.12`.

## [11.4.0](https://github.com/anzusystems/common-bundle/compare/11.3.0...11.4.0) (2026-08-05)

### Features
* New opt-in `mcp` config section (disabled by default — upgrading without enabling it requires no new packages, env variables or infrastructure) built on `symfony/mcp-bundle`: `McpController` with streamable HTTP transport, DNS-rebinding protection (`allowed_hosts`, required non-empty) and a per-user sliding-window rate limit; `McpToolExecutor` translating `McpToolInputException`, `AccessDeniedException` and a configurable `tool_error_exceptions` FQCN-to-message map into tool error results while logging every call to the `mcp` monolog channel and a capped `mcpLogs` mongo collection; `StrictToolArgumentsRequestHandler` rejecting tool calls with unknown arguments.
* Diagnostic MCP tools `search_app_logs`, `search_audit_logs` and `get_logs_by_context` over the bundle-owned `appLogs`/`auditLogs` collections and the new `mcpLogs` collection, correlated by `contextId`, windows capped at 31 days and results at 50 rows with long fields truncated.
* `anzu:mcp:create-log-collection` command provisioning the capped `mcpLogs` collection idempotently; the mcp mongo connection defaults to the `logs.journal.mongo` connection, so no extra env variables are needed in the default setup.
* `JournalLogRepository::findLatest()`, `AuditLogRepository::findLatest()` and `findLatestByContextId()` — filterable newest-first raw log searches on a new shared `AbstractLogRepository` base.
* `McpCompilerPass` overriding the McpBundle `mcp.server.controller` and `cache.mcp.sessions` definitions after extension merge, so the bundle controller (rate limit, audit-log exclusion, allowed hosts) and the configured session cache pool always win regardless of bundle order.
* See `src/Resources/doc/mcp.md` for the enable checklist (requires `symfony/mcp-bundle` + `symfony/rate-limiter`, the `logs` section enabled, host-owned `config/packages/mcp.php` with `client_transports.http: true` and a route import; the MCP endpoint ships without authentication — pair it with the personal access tokens from `anzusystems/auth-bundle`).

### Changes
* `JournalLogRepository` and `AuditLogRepository` now extend the new `AbstractLogRepository` (public API unchanged).
* New `conflict` with `symfony/mcp-bundle >=0.11` — the MCP integration compiles against the 0.10 SDK internals.

## [11.3.0](https://github.com/anzusystems/common-bundle/compare/11.2.0...11.3.0) (2026-07-13)

### Features
* New `LogContextContentProcessor` — expands the JSON-encoded `LogContext::content` string back into an array for handlers that report structured context. Without it, structured log context (e.g. `['taskId' => 1, 'detail' => 'reason']`) reaches Sentry as one opaque JSON string inside `monolog.context.content` — not searchable and easy to miss. Registered as a plain service (no `monolog.processor` tag) on purpose, so the journal/audit mongo pipeline keeps persisting `content` as a string; apps push it onto their outbound handler:
```php
$services
    ->set('sentry.monolog.handler', SentryHandler::class)
    ->arg('$hub', service(HubInterface::class))
    ->arg('$level', Level::Warning)
    ->arg('$bubble', true)
    ->arg('$fillExtraContext', true)
    ->call('pushProcessor', [service(LogContextContentProcessor::class)])
;
```

## [11.2.0](https://github.com/anzusystems/common-bundle/compare/11.1.1...11.2.0) (2026-07-03)

### Features
* New `HttpExceptionHandler` — standardized JSON error response (`error`, `detail`, `contextId`) for any unhandled `HttpException`, preserving the exception's original status code (429, 503, ...) instead of falling through to the default handler as 500. Registered after the more specific handlers (`AccessDeniedExceptionHandler`, `NotFoundExceptionHandler`, ...).
* `ExceptionHandlerCompilerPass` now sorts exception handlers by the `priority` attribute of the `anzu_systems_common.logs.exception_handler` tag (high → low). Handlers without an explicit priority keep the default `0`; the built-in `HttpExceptionHandler` registers with `-100`, so more specific handlers always take precedence:
```php
$definition->addTag(AnzuSystemsCommonBundle::TAG_EXCEPTION_HANDLER, ['priority' => -100]);
```

## [10.0.0](https://github.com/anzusystems/common-bundle/compare/9.4.0...10.0.0) (2024-10-30)

### Features
 * App logger is the default logger expected to be logged to Sentry or Syslog and log errors, not mongodb. To keep logging some other data in Mongodb, new journal logger was created. 

### Changes
* BC change: `anzu_mongo_app_log_collection` was renamed to `anzu_mongo_journal_log_collection`
* BC change: routing changes - `app` was renamed to `journal`
Before:
```php
    $routes
        ->add('anzu_common.logs.app_list', '/api/adm/v1/log/app')
            ->methods([Request::METHOD_GET])
            ->controller([LogController::class, 'getAppLogs'])
    ;

    $routes
        ->add('anzu_common.logs.app_get_one', '/api/adm/v1/log/app/{id}')
            ->methods([Request::METHOD_GET])
            ->controller([LogController::class, 'getOneAppLog'])
    ;
```

Now:
```php
    $routes
        ->add('anzu_common.logs.journal_list', '/api/adm/v1/log/journal')
            ->methods([Request::METHOD_GET])
            ->controller([LogController::class, 'getJournalLogs'])
    ;

    $routes
        ->add('anzu_common.logs.journal_get_one', '/api/adm/v1/log/journal/{id}')
            ->methods([Request::METHOD_GET])
            ->controller([LogController::class, 'getOneJournalLog'])
    ;
```

* BC change: configuration change

Before:
```php
    $logsConfig
        ->app()
            ->ignoredExceptions([
                NotFoundHttpException::class,
                AccessDeniedException::class,
                UnauthorizedHttpException::class,
                ValidationException::class,
            ])
            ->mongo()
                ->uri(env('ANZU_MONGODB_APP_LOG_URI'))
                ->username(env('ANZU_MONGODB_APP_LOG_USERNAME'))
                ->password(env('ANZU_MONGODB_APP_LOG_PASSWORD'))
                ->database(env('ANZU_MONGODB_APP_LOG_DB'))
                ->ssl(env('ANZU_MONGODB_APP_LOG_SSL')->bool())
                ->collection('appLogs')
    ;
```

Now:
```php
    $logsConfig
        ->app()
            ->ignoredExceptions([
                NotFoundHttpException::class,
                AccessDeniedException::class,
                UnauthorizedHttpException::class,
                ValidationException::class,
            ])
    ;

    $logsConfig
        ->journal()
            ->mongo()
                ->uri(env('ANZU_MONGODB_APP_LOG_URI'))
                ->username(env('ANZU_MONGODB_APP_LOG_USERNAME'))
                ->password(env('ANZU_MONGODB_APP_LOG_PASSWORD'))
                ->database(env('ANZU_MONGODB_APP_LOG_DB'))
                ->ssl(env('ANZU_MONGODB_APP_LOG_SSL')->bool())
                ->collection('appLogs')
    ;
```

## [8.0.0](https://github.com/anzusystems/common-bundle/compare/7.0.0...8.0.0) (2024-05-29)
### Features
* Added command `anzusystems:user:sync-base` for loading basic user set (depends on `user_sync_data` configuration)
* Added `BaseUserDto` to `UserDto`, added `UserTracking` and `TimeTracking` fields 
* Added `mapDataFn` to `findByApiParams` and `findByApiParamsWithInfiniteListing` functions

### Changes
* BC change -> Abstract voter expects `ROLE_SUPER_ADMIN` instead of `ROLE_ADMIN` to grant full access

## [7.0.0](https://github.com/anzusystems/common-bundle/compare/6.0.4...7.0.0) (2024-05-13)
### Changes
* Fix sending job with old status to event dispatcher and not updating modifiedBy by @pulzarraider in #56
* Update to anzusystems/serializer-bundle 4.0 by @pulzarraider in #57
Read the UPGRADE.md if you want to update to this version.
