Re-apply test user fixtures to the Docker database. Run this after a Docker volume reset or if test users are missing.

```bash
docker compose exec -T db mariadb -u ricsun -ppassword richmondsunlight < deploy/mysql/test-users.sql
```
