<?php

class Vote
{
    public $lis_id;
    public $session_id;
    public $session_year;

    # Take an LIS ID, return a vote tally.
    public function get_aggregate()
    {

        # Make sure we've got the information that we need.
        if (empty($this->lis_id)) {
            return false;
        }

        if (empty($this->session_id) && empty($this->session_year)) {
            return false;
        }

        # Check that the data is clean.
        if (mb_strlen($this->lis_id) > 12) {
            return false;
        }
        if (isset($this->session_id) && mb_strlen($this->session_id) > 4) {
            return false;
        }
        if (isset($this->session_year) && mb_strlen($this->session_year) <> 4) {
            return false;
        }

        $database = new Database();
        $database->connect_mysqli();

        # If we have a session year, but not a session ID, look up the session ID.
        if (empty($this->session_id) && !empty($this->session_year)) {
            $sql = 'SELECT id
					FROM sessions
					WHERE year = ?
					AND suffix IS NULL';
            $result = mysqli_execute_query($GLOBALS['db'], $sql, [$this->session_year]);
            if (mysqli_num_rows($result) == 0) {
                die('No such vote found.');
            }
            $session_info = mysqli_fetch_assoc($result);
            $this->session_id = $session_info['id'];
        }

        /*
         * Query the DB.
         */
        $sql = 'SELECT chamber, outcome, tally
				FROM votes
				WHERE lis_id = ?
				AND session_id = ?';
        $result = mysqli_execute_query($GLOBALS['db'], $sql, [$this->lis_id, $this->session_id]);
        if (mysqli_num_rows($result) == 0) {
            die('No such vote found.');
        }

        $vote = mysqli_fetch_assoc($result);
        $vote = array_map(stripslashes_nullsafe(...), $vote);
        return $vote;
    }

    /*
     * Get detailed information about how individual legislators voted, or false if there's no
     * record of how any of them did. (A vote can have a tally but no record of each member's
     * vote, and a member's vote whose legislator isn't known can't be listed.)
     */
    public function get_detailed()
    {

        # Make sure we've got the information that we need.
        if (!isset($this->lis_id) || empty($this->lis_id)) {
            return false;
        }

        if (!isset($this->session_id) || empty($this->session_id)) {
            return false;
        }

        # Check that the data is clean.
        if (mb_strlen($this->lis_id) > 12) {
            return false;
        }
        if (mb_strlen($this->session_id) > 3) {
            return false;
        }

        $database = new Database();
        $database->connect_mysqli();

        // The following bit was commented out of the WHERE portion of this query:
        //
        // AND votes.session_id='.$bill['session_id'].'
        //
        // When bills survive until the following session, and then are voted on anew, they're odd,
        // because they exist twice in Richmond Sunlight. So we can't make the query unique by session
        // ID. OTOH, if LIS vote IDs aren't unique, this may prove to be problematic.
        $sql = 'SELECT people.name, people.shortname,
				representatives_votes.vote, terms.party,
				terms.chamber, terms.address_district AS address,
				DATE_FORMAT(terms.date_started, "%Y") AS started,
				districts.number AS district
				FROM votes
				INNER JOIN representatives_votes
					ON votes.id = representatives_votes.vote_id
				INNER JOIN people
					ON representatives_votes.representative_id = people.id'
                . Legislator::termJoin('representatives_votes.representative_id', 'votes.date', 'votes.chamber') . '
				LEFT JOIN districts
					ON terms.district_id=districts.id
				WHERE votes.lis_id = ? AND votes.session_id = ?
				ORDER BY vote ASC, people.name COLLATE utf16_unicode_ci ASC';
        $result = mysqli_execute_query($GLOBALS['db'], $sql, [$this->lis_id, $this->session_id]);
        if (mysqli_num_rows($result) < 1) {
            return false;
        }

        # Store all of the resulting data in an array, since we have to reuse it a couple of times.
        $legislators = [];
        while ($legislator = mysqli_fetch_assoc($result)) {
            $legislators[] = $legislator;
        }

        return $legislators;
    }
}
