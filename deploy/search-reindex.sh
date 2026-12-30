#!/bin/bash
#
# Rebuilds Manticore's search indexes: bills, every bill, nightly, and bills_delta, the bills
# changed since bills was built, every five minutes (see deploy/manticore.conf). videos and
# videos_delta are rebuilt in the same way, and the rest nightly. Run by the systemd
# units in deploy/systemd/, as the user searchd runs as; postdeploy.sh installs it as
# /usr/local/sbin/rs-search-reindex.
#
#   rs-search-reindex nightly   all of them
#   rs-search-reindex delta     bills_delta and videos_delta, or all if bills is missing or overdue
#
# The delta is rebuilt only while the legislature is busy: in legislative season (November through
# April) or in session (as settings.inc.php's LEGISLATIVE_SEASON and IN_SESSION say). Otherwise, the
# nightly rebuild is enough, and the delta does nothing, unless bills is missing or overdue.
#
# Two never run at once: the delta skips its turn while anything else is indexing, and the
# nightly rebuild waits for a delta to finish.

set -u

MODE="${1:-}"

CONF=/etc/manticoresearch/manticore.conf
DATA=/var/lib/manticore
PIDFILE=/run/manticore/searchd.pid

if [[ "$MODE" != nightly && "$MODE" != delta ]]; then
    echo "Usage: $0 nightly|delta" >&2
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
        MEM_LIMIT=32M
        SINCE=$(( $(stat -c %Y "$DATA/bills.sph") - OVERLAP ))
        index bills_delta
        status=$?
        # And the videos changed since videos was built, if it has been (if not, the nightly
        # rebuild, or postdeploy.sh, builds it).
        if [[ -f "$DATA/videos.sph" ]]; then
            SINCE=$(( $(stat -c %Y "$DATA/videos.sph") - OVERLAP ))
            index videos_delta || status=1
        fi
        exit $status
    fi
    echo "bills is missing or more than 36 hours old, so rebuilding it too"
else
    flock 9
fi

# Build an index and its delta, and swap them in together, so that the delta is emptied only as
# the index is replaced. (Were bills_delta to lose a bill first, bills's copy would stay hidden; see
# manticore.conf.)
# If either is new (not yet served), each is built on its own: one already served is swapped in, and
# a new one is served once searchd restarts.
#
# When searchd swaps in both at once, the delta's kill-list isn't applied to the new index (whatever
# Manticore's manual says of rotating a kill-list's target), so both copies of each bill in the delta
# are counted: a search's total_found, and so its pages, can be twice what there is. So once both
# are in, the delta is built and swapped in again on its own, which applies it, as each delta run
# does. (With the same $SINCE, it has every bill it had, so none of bills's copies is left hidden.)
pair() {
    if served "$1" && served "$2"; then
        index "$1" "$2" || return
        rotated "$1" "$2" || return
        index "$2"
    else
        index "$1" && index "$2"
    fi
}

# Wait (for up to five minutes) until searchd has swapped in the given indexes, after indexer has
# signaled it to, which it does once it has loaded them: until it has renamed their new files.
rotated() {
    local name tries waiting
    for (( tries = 0; tries < 3000; tries++ )); do
        waiting=false
        for name in "$@"; do
            if [[ -e "$DATA/$name.new.sph" ]]; then waiting=true; fi
        done
        if [[ "$waiting" = false ]]; then return 0; fi
        sleep 0.1
    done
    echo "searchd hasn't swapped in $* after five minutes" >&2
    return 1
}

SINCE=$(( $(date +%s) - OVERLAP ))
pair bills bills_delta
status=$?

# Videos, the same way.
pair videos videos_delta || status=1

# The indexes of legislators and committees, and of what search suggests and corrects spelling by,
# each on its own, so that a new one is built in place (and served once searchd restarts) while the
# others are swapped in.
for name in people committees suggestions spelling; do
    index "$name" || status=1
done
exit $status
