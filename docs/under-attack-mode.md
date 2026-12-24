# Under Attack Mode

When crawlers or an attack give the web server more than it can handle, it turns on Cloudflare's
[Under Attack Mode](https://developers.cloudflare.com/fundamentals/reference/under-attack-mode/),
which makes every visitor pass a browser check first. Once things have been normal for 30 minutes, it
turns it off again. Each change is announced in Slack.

`under-attack-mode.timer` (systemd, production only) runs `deploy/under-attack-mode.php` every minute.
The rules, and the numbers below, are in `class.UnderAttackMode.php`:

- **On** when two checks in a row find either of these:
  - **An excessive load:** a 1-minute load average of at least 2 per CPU (4, on a server with two),
    at least half of it Apache's.
  - **Every Apache worker busy:** connections waiting for Apache to accept them, each second for five
    seconds. A free worker would accept them at once.
- **Off** after 30 minutes with the 5-minute load average below 1 per CPU, and workers free. The
  security level goes back to what it was before.
- If somebody turned it on by hand, it's left on. If somebody turns it off by hand, it isn't turned
  on again until things have been normal for 30 minutes.
- If Cloudflare challenges the site's own requests to its API, it's turned off at the next check, and
  not tried again for an hour.

Neither depends on Apache's `MaxRequestWorkers` or the size of the EC2 instance, so change those
freely, with nothing to update here.

Load average counts processes that are using or waiting for the CPU or disk. Workers that are all
waiting on the network (for the database, or the API) don't raise it, which is why busy workers are
looked for separately. That also means a database outage can turn on Under Attack Mode, which won't
help: check the database, and restart Apache if its workers stay stuck after the database recovers.

## Setting it up

In Cloudflare, before deploying this:

1. Create a [configuration rule](https://developers.cloudflare.com/rules/configuration-rules/) that
   sets **I'm Under Attack** to off for the hostnames that programs and video players use, since they
   can't pass a browser check. (The site gets its pages' data from the API through Cloudflare, too.)

   ```
   (http.host in {"api.richmondsunlight.com" "downloads.richmondsunlight.com" "video.richmondsunlight.com"})
   ```
2. Add the **Zone > Zone Settings > Edit** permission to the API token that's in the GitHub secret
   `CLOUDFLARE_API_TOKEN`. Keep its Cache Purge permission.

Then, on the server, after deploying:

```bash
# The load, any waiting connections, and the security level, changing nothing
sudo -u ubuntu php /var/www/richmondsunlight.com/deploy/under-attack-mode.php --status

systemctl list-timers under-attack-mode.timer
journalctl -u under-attack-mode
```

`--status` shows that the token can read the security level, not that it can change it.

RSS readers and other programs that fetch pages from www can't pass the check either, so they fail
while it's on. Cloudflare doesn't document whether search engines' crawlers are exempt.

## Turning it off

```bash
sudo systemctl disable --now under-attack-mode.timer
```

Deployments leave it disabled. If Under Attack Mode is on at the time, turn it off in Cloudflare.
