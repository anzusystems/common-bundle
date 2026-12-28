API usage summary
=================

The hourly API usage summary is a MySQL table that the bundle computes from the `apiLogs` collection
(see [API log](mcp.md#api-log)). Mongo keeps the records for `ApiLog::RETENTION_DAYS` (31 days); the summary keeps its
rows as long as the host wants and answers the statistics without scanning the records.

## Hourly API usage summary

A row of `AbstractApiUsageHourly` sums the records of one UTC hour for one key:
`hour, channel, subjectType, subjectId, credentialType, credentialId, operation`. A row is only inserted, never changed.

| Field | Content |
|---|---|
| `hour` | start of the UTC hour |
| `channel` | `ApiLogChannel` |
| `subjectType`, `subjectId` | the owner (`user`); `null` for a rejected authentication without a known token and for a 403 or 429 without a user |
| `credentialType`, `credentialId` | the connection (`McpAuthMethod` and its id) |
| `operation` | the tool; `null` for rows without a tool |
| `credentialName`, `credentialClientId`, `clientName` | from the newest record of the hour, `credentialName` without the spaces around it |
| `calls` | `toolCall` records of every `outcome` |
| `writes` | successful tool calls of write tools |
| `confirmations` | `confirmation` records |
| `errors`, `denied`, `limited` | tool calls by `outcome` (`error`, `denied`, `limited`) and `accessDenied` / `rateLimited` records; a `clientError` is in none of them |
| `authFailures` | `authFailure` records except `missingToken` |
| `unknownTokenFailures` | `authFailure` records with `malformedToken`, `unknownToken` or `legacyTokenRejected` |
| `expiredTokenFailures` | `authFailure` records with `expired`; `authFailures` counts them too |
| `distinctIps` | distinct IP addresses of the hour, without `connection` records |
| `durationMsSum`, `durationMsMax`, `responseBytesSum` | of the tool calls |
| `breakdown` | JSON of `ApiUsageBreakdown` |
| `lastSeenAt` | the newest record of the hour |

`breakdown` is `{countries: [{value, count}], asns: [{value, count}], userAgentFamilies: [{value, count}]}` with at most
10, 10 and 5 values, sorted by `count`. `value: null` is a request without the `CF-IPCountry` or `X-Client-Asn` header;
an ASN is text. `ApiUsageBreakdown::FIELD_*` are the keys. `connection` and `authFailure` records count into none of the
values: a connection may be created in a console command or in a browser, not by the client that uses it, and anyone can
send a rejected token.

A key whose counters are all zero (only `connection` records, or only `missingToken`) gets no row
(`AbstractApiUsageHourly::hasCounts()`). For a run without options and for `--yesterday` an hour changed when its number of rows, the newest `lastSeenAt` or the sum of
the counters in `AbstractApiUsageHourly::DIGEST_COUNTER_FIELDS` (`getDigestCounters()`) differs from the stored rows.

`ApiLogFinder::findAuthFailureIpGroups()` leaves out `missingToken` like `authFailures`, unless `failureReasons` of the
filter asks for it.

## Enabling

1. Create the entity of the host. The table, the unique key and the indexes are part of the contract of the bundle:
   ```php
   use AnzuSystems\CommonBundle\Domain\ApiUsage\Repository\ApiUsageHourlyRepository;
   use AnzuSystems\CommonBundle\Entity\AbstractApiUsageHourly;
   use Doctrine\ORM\Mapping as ORM;

   #[ORM\Entity(repositoryClass: ApiUsageHourlyRepository::class, readOnly: true)]
   #[ORM\Table(name: 'api_usage_hourly')]
   #[ORM\UniqueConstraint(name: 'UNIQ_hour_key', columns: ['hour', 'channel', 'subject_type', 'subject_id', 'credential_type', 'credential_id', 'operation'])]
   #[ORM\Index(name: 'IDX_subjectType_subjectId_channel_hour', columns: ['subject_type', 'subject_id', 'channel', 'hour'])]
   #[ORM\Index(name: 'IDX_credentialType_credentialId_channel_hour', columns: ['credential_type', 'credential_id', 'channel', 'hour'])]
   class ApiUsageHourly extends AbstractApiUsageHourly
   {
   }
   ```
   `channel` comes before `hour` in both indexes because every query of `ApiUsageHourlyFinder` has `channel = ?`: the
   `hour` ranges are read from the index. The recompute and the cleanup filter only by `hour` and use the unique key,
   which starts with it. The enum columns are 32 characters long so that the unique key fits into the 3 072 bytes of an
   InnoDB key.
2. Point the bundle to it:
   ```yaml
   anzu_systems_common:
       api_log:
           usage_hourly_entity_class: App\Entity\ApiUsageHourly
           usage_hourly_retention_days: 181
   ```
   Without `usage_hourly_entity_class` the bundle registers neither the summary, nor the recompute, nor the command. It
   requires the `logs` section. `usage_hourly_retention_days` is at least `ApiLog::RETENTION_DAYS`; a shorter retention
   would delete hours that `--from` can still recompute. Without it nothing is deleted.
3. Map the `Entity` namespace of the bundle in Doctrine, as for the other mapped superclasses of the bundle, and
   generate the migration with `doctrine:migrations:diff`. The `breakdown` column is plain `json`, the host registers
   nothing for it. `credentialName` has the collation `utf8mb4_bin`, so `Cursor` and `cursor` are two clients in every
   statistic; check that the migration has it.
4. The reading queries use `JSON_TABLE`, so the database is MySQL 8. The recompute and `ApiLogFinder` aggregate the API
   log with `$topN`, so MongoDB is 5.2 or newer.
5. Run PHP in UTC (`date.timezone = UTC`), in the web application and in the console. The recompute stores UTC hours, but
   Doctrine reads the `hour` column in the time zone of PHP: another zone shifts the hours of the statistics, and every
   run rewrites the hours that did not change.

After a revert to a version without the channel `ext`, the rows with this value can stay: the older version reads the
summary of one channel only. The records in `apiLogs` have to be deleted, see [API log](mcp.md#api-log).

## Recompute

```console
$ bin/console anzu:api-usage:process
$ bin/console anzu:api-usage:process --yesterday
$ bin/console anzu:api-usage:process --from=2026-12-01 --to=2026-12-15
```

* Without options: the hours from the start of the hour two hours ago to the end of the current hour. The hours whose
  summary changed are replaced in one transaction; an hour without a change stays. Then the command passes the window
  to the anomaly detector.
* `--yesterday`: the whole previous UTC day, hour by hour. After it the command deletes, in batches, the rows older than
  the start of the UTC day `today − usage_hourly_retention_days`; without that option it deletes nothing.
* `--from` and `--to`: whole UTC days, both included, from the first day that the API log still holds whole
  (`ApiLog::RETENTION_DAYS - 1`, 30 days back) to today. The day before it is already partly deleted, and its recompute
  would drop the hours without records from the summary. Every hour of the range is replaced, also one whose counters did
  not change. Use it to fill the summary after `api_log.enabled` was turned on, or to repair stored values such as the
  names of the connections. It does not delete the expired rows and does not call the detector. `ApiUsageProcessFacade::processDays()` checks the range and
  throws `InvalidApiUsageRangeException` before it changes anything.
* `--yesterday` together with `--from` or `--to`, only one of `--from` and `--to`, a day that is not `YYYY-MM-DD`, `--to`
  before `--from` or after today, or `--from` older than 30 days is `INVALID`.

Every run takes the lock `api_usage_process` of `ApiUsageProcessLock` without waiting. A run without options reads its
three hours at once and renews the lock before the detector; the other runs renew it before each hour and after each
batch of the cleanup. When another run holds it, the command logs a warning; without options it ends with `SUCCESS` (the
next run comes in 10 minutes), with `--yesterday` or `--from`/`--to` with `FAILURE`, so a cron monitor shows the missed
day.

Add the command to `settings.unlocked_commands`: the lock of `CommandLockSubscriber` would otherwise share one lock
between both cron lines and a manual run, and the second one would end with code 113 without a word. A suggested
crontab runs the command every 10 minutes and once a day with `--yesterday` in a minute that is not a multiple of 10;
both runs share the `api_usage_process` lock anyway.

## Anomaly detector

A service with the id `ApiUsageAnomalyDetectorInterface` gets `detect(ApiUsageProcessedHours)` after the recent hours
were written and committed, still under the lock. `ApiUsageProcessedHours` carries `from`, `until` and `groups`, the
`ApiLogHourlyGroup` records of the window in all channels. Without such a service the command only recomputes. An
exception of the detector fails the command. A detector that runs long calls `ApiUsageProcessLock::renew()` between
its steps; `false` means another process took the lock over, and the detector stops.

## Reading

`ApiUsageHourlyFinder` reads the summary for an admin API. The methods take an `ApiUsageHourlyFilter`: `channel`,
the `from` and `until` hours, and optionally `userId` or one connection (`credentialType`, `credentialId`) or
`credentialName`. `createPreviousPeriodFilter()` gives the same filter for the equally long period that ends at
`from`. Only `findConnectionHistories()` takes the channel, a batch of connections and its own `from` and `until` instead.

* `findTotals()`: `ApiUsageTotals` of the filter.
* `findSeries()`: the calls in time for the `limit` largest keys (`ApiUsageSeriesBy`: `client`, `connection` or `user`),
  and the sum of all other keys. Without `daySegments` the points are hours; with `ApiUsageDaySegment` list (UTC range and offset
  of each local day part, in time order) they are local days and `at` is the local midnight, also on a day when the
  offset changes. The first segment has the offset valid at the local midnight of the first day, not the one valid at
  `from`: when `from` is later on the day the offset changes, the list still starts with the segment before the change.
  `ApiUsageKeySeries::getKey()` is the key of a series: the key of the connection,
  `ApiLogCredential::createKey()`, by connection, and the key of the client, `ApiLogCredential::createClientKey()`
  (`"{credentialType}:{credentialName}"`, an empty name without one), by client. By user it is
  `"{credentialType}:user:{userId}"`: a user with both credential types has two series, and only these series have a
  `userId`.
* `findUserStats()`: the users with the most calls, with the calls of the previous period.
* `findToolStats()`, `findClientStats()`: the tools and clients with the most calls.
* `findConnectionStats()`: the connections of one user, with their countries.
* `findConnectionHistories()`: the hours, countries, ASNs and User-Agent families of a batch of connections over all
  tools; the tools the caller names only get their own call counts in `operationCalls` of each hour. Keyed by
  `ApiLogCredential::getKey()`.

The caller sets the limits. `ApiUsageTotals`, the `*Stats` classes and `ApiUsagePoint` carry `#[Serialize]`, so an API
returns them as they are. The results of `findSeries()` and `findConnectionHistories()` do not, an API maps them itself.

## User-Agent family

`UserAgentFamilyResolver::resolve(?string $userAgent): string` gives the family of a User-Agent, lower case:

* empty or `null` → `unknown`;
* `compatible; Name/` → `name`;
* starts with `Mozilla/` → `browser`;
* otherwise the first token before `/` or a space, `unknown` without one.

`UserAgentFamilyResolver::resolveFamilyCounts(list<ApiLogValueCount> $userAgents): list<ApiLogValueCount>` adds up the
counts of the User-Agents of one family; the most frequent family comes first, families with the same count by name.
The recompute counts `breakdown.userAgentFamilies` with it.
