#!/bin/bash
#
# Rebuilds the search indexes: bills, every bill, nightly, and bills_delta, the bills changed since
# bills was built, every five minutes (see deploy/manticore.conf). With Manticore, people and
# committees are rebuilt nightly too. Run by the systemd units in deploy/systemd/, as the user
# searchd runs as; postdeploy.sh installs it as /usr/local/sbin/rs-search-reindex.
#
#   rs-search-reindex manticore|sphinx nightly   all of them
#   rs-search-reindex manticore|sphinx delta     bills_delta, or all if bills is missing or overdue
#
# The delta is rebuilt only while the legislature is busy: in legislative season (November through
# April) or in session (as settings.inc.php's LEGISLATIVE_SEASON and IN_SESSION say). Otherwise, the
# nightly rebuild is enough, and the delta does nothing, unless bills is missing or overdue.
#
# Two never run at once: the delta skips its turn while anything else is indexing, and the
# nightly rebuild waits for a delta to finish.

set -u

ENGINE="${1:-}"
MODE="${2:-}"

case "$ENGINE" in
    manticore)
        CONF=/etc/manticoresearch/manticore.conf
        DATA=/var/lib/manticore
        PIDFILE=/run/manticore/searchd.pid
        ;;
    sphinx)
        CONF=/etc/sphinxsearch/sphinx.conf
        DATA=/var/lib/sphinxsearch/data
        PIDFILE=/var/run/sphinxsearch/searchd.pid
        ;;
esac
if [[ -z "${CONF:-}" || ( "$MODE" != nightly && "$MODE" != delta ) ]]; then
    echo "Usage: $0 manticore|sphinx nightly|delta" >&2
    exit 2
fi

# bills_delta's changes overlap bills by this much: more than building bills takes (about a minute
# and a half), since bills has what its query found when it began, not when it was finished.
OVERLAP=900

# Is searchd running, and has it this index? Then a new one must be built beside it, and swapped in
# by searchd (--rotate). Otherwise, it's built in place: rotating needs a running searchd to signal,
# and replaces only an index it's already serving, so a new index is served once searchd starts or
# restarts.
served() {
    [[ -f "$PIDFILE" && -f "$DATA/$1.sph" ]]
}

# indexer takes all of its mem_limit at the start, however little it indexes: 256 MB, from a server
# with less than a gigabyte. That's fine nightly, but bills_delta, every five minutes, gets 32 MB
# (about 67 MB in all), which is plenty for it.
MEM_LIMIT=

# Run indexer on the given indexes, with bills_delta's {DELTA_SINCE} filled in as $SINCE, and
# mem_limit replaced by $MEM_LIMIT (if set), from a copy of the config readable only by this user
# (it has the database's password).
index() {
    local conf status rotate=--rotate
    for name in "$@"; do
        served "$name" || rotate=
    done
    conf=$(mktemp) || return 1
    sed -e "s/{DELTA_SINCE}/$SINCE/g" \
        -e "${MEM_LIMIT:+s/^\([[:space:]]*mem_limit[[:space:]]*=\).*/\1 $MEM_LIMIT/}" \
        "$CONF" > "$conf"
    indexer --config "$conf" "$@" $rotate
    status=$?
    rm -f "$conf"
    return $status
}

# Is the legislature busy? LEGISLATIVE_SEASON is November through April, Eastern time. IN_SESSION is
# from the start of SESSION_START's day to the start of SESSION_END's, which postdeploy.sh writes
# to SESSION_FILE (as Unix times, from PHP's strtotime(), since this can't read settings.inc.php).
# Without that file, assume the legislature is busy.
SESSION_FILE=/etc/rs-search-reindex.session
busy() {
    local month start end now
    month=$(TZ=America/New_York date +%-m)
    (( month >= 11 || month <= 4 )) && return 0
    read -r start end 2> /dev/null < "$SESSION_FILE" || return 0
    [[ "$start" =~ ^[0-9]+$ && "$end" =~ ^[0-9]+$ ]] || return 0
    now=$(date +%s)
    (( now >= start && now <= end ))
}

# Lock the index directory itself, rather than a lock file that one user (root, run by hand) could
# create and another (manticore) then couldn't open.
exec 9< "$DATA" || exit 1

if [[ "$MODE" == delta ]]; then
    flock -n 9 || exit 0
    # If bills is missing, or more than 36 hours old (the nightly rebuild has failed, and
    # bills_delta is growing), rebuild both.
    if [[ -f "$DATA/bills.sph" && -n "$(find "$DATA/bills.sph" -mmin -2160)" ]]; then
        busy || exit 0
        SINCE=$(( $(stat -c %Y "$DATA/bills.sph") - OVERLAP ))
        MEM_LIMIT=32M
        index bills_delta
        exit
    fi
    echo "bills is missing or more than 36 hours old, so rebuilding it too"
else
    flock 9
fi

# Build both, and swap them in together, so that bills_delta is emptied only as bills is replaced.
# (Were bills_delta to lose a bill first, bills's copy would stay hidden; see manticore.conf.)
SINCE=$(( $(date +%s) - OVERLAP ))
if served bills && ! served bills_delta; then
    # bills_delta is new: bills is swapped in, and bills_delta served once searchd restarts.
    index bills && index bills_delta
else
    index bills bills_delta
fi
status=$?

# The indexes of legislators and committees (Manticore's alone), each on its own, so that a new one
# is built in place (and served once searchd restarts) while the other is swapped in.
if [[ "$ENGINE" == manticore ]]; then
    for name in people committees; do
        index "$name" || status=1
    done
fi
exit $status
