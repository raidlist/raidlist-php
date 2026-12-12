# raidlist/php

Let players vote for your server on [Raidlist](https://raidlist.eu) and reward them. One file, PHP 8.1+, ext-curl, no framework.

```bash
composer require raidlist/php
```

(Or copy `src/Raidlist.php` and `require` it.)

You need your **server id** (`srv_…`) and the **signing secret** (`rl_sig_…`) from Owner › Vote API. Set your pingback URL there too.

```php
$raidlist = new Raidlist\Raidlist(server: 'srv_…', secret: getenv('RAIDLIST_SECRET'));
```

## Vote page

```php
echo $raidlist->widget($user->id, lang: 'de', theme: 'dark'); // theme: light, dark or auto (default); bot check, cooldown and result all happen inside the Raidlist frame
```

## React, Vue or plain HTML frontend

Add a `ticket.php` the component can call (it uses your session login):

```php
session_start();
$raidlist->ticketEndpoint($_SESSION['user_id'] ?? null); // 401 for guests
```

Then the frontend needs nothing but `<raidlist-vote ticket-url="/ticket.php" lang="de">` (or `@raidlist/react` / `@raidlist/vue` with that `ticketUrl`).

## Pingback (`pingback.php`)

```php
$raidlist->pingback(fn (string $account, string $voteId, array $vote) => giveVotePoints($account));
```

- Checks the `Raidlist-Signature` header (401 if wrong) and answers the request itself.
- Calls your function once per `vote_id`, only for `counted` votes. `pingback($reward, rewardDiscounted: true)` also rewards `discounted` ones.
- Duplicates are remembered as marker files in `sys_get_temp_dir()/raidlist-votes` (option `seenDir`). **More than one web server, or a temp folder that gets cleared?** Point `seenDir` at shared, persistent storage, or a retried pingback can reward twice. A unique index on `vote_id` in your own table is the safest guard.
- If your function throws, the answer is 500 and Raidlist retries later.

Framework with its own request/response objects? `[$status, $json] = $raidlist->handle($rawBody, $signatureHeader, $reward);`
and `[$status, $json] = $raidlist->ticketResponse($userId);`

## More

```php
Raidlist\Raidlist::verify($header, $body, $secret);                    // just check a signature
(new Raidlist\Raidlist('srv_…', $secret, apiKey: 'rl_live_…'))->lookup($voteId); // GET /v1/votes/{id}
```

With a test key's secret, the player ids `test:counted`, `test:discounted`, `test:cooldown` and `test:check_failed` force a result.

## License

MIT
