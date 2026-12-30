<?php

declare(strict_types=1);

/**
 * Aggregates published comments for a bill from direct posts and Photosynthesis notes.
 */
class Comments
{
    /** @var int|string|null */
    public $bill_id;

    /** @var stdClass|null */
    public $config;

    /**
     * A comment, as HTML that's safe to show. Comments are stored with what HTML strip_tags()
     * leaves when they're posted, which keeps attributes (onclick, javascript: links, and all), so
     * they must go through this wherever they're shown. It allows what portfolio notes allow (see
     * Portfolio::notes_html()), which is what the comment form allows, and makes paragraphs.
     */
    public static function html($comment): string
    {
        return Portfolio::notes_html($comment);
    }

    /**
     * Retrieve all comments related to the configured bill.
     *
     * @return array|false Array of comment data keyed by timestamp, or false when none exist.
     */
    public function get()
    {
        if (empty($this->bill_id)) {
            return false;
        }

        $this->config ??= new stdClass();

        if (!isset($this->config->get_all) || $this->config->get_all === true) {
            $this->config->get_comments = true;
            $this->config->get_photosynthesis = true;
        }

        $database = new Database();
        $database->connect_mysqli();

        // We need the bill's summary hash and session to gather comments from identical bills.
        $result = mysqli_execute_query(
            $GLOBALS['db'],
            'SELECT id, summary_hash, session_id FROM bills WHERE id = ?',
            [(int) $this->bill_id]
        );
        $billInfo = mysqli_fetch_assoc($result);
        if (!is_array($billInfo)) {
            return false;
        }

        // Initialize the array to store comments.
        $comments = [];

        // If instructed to retrieve directly posted comments.
        if ($this->config->get_comments === true) {
            // Start with directly posted comments: this bill's, and its companions'. The bills are
            // found first, by their indexes. Matching either in the WHERE, with OR, reads every
            // comment on the site.
            $sql = 'SELECT comments.name, comments.date_created, comments.email, comments.url,
					comments.comment, UNIX_TIMESTAMP(comments.date_created) AS timestamp,
					comments.editors_pick, users.representative_id
					FROM (
						SELECT ' . (int) $this->bill_id . ' AS id
						UNION
						SELECT id
						FROM bills
						WHERE session_id=' . (int) $billInfo['session_id'] . '
						AND summary_hash="' . mysqli_real_escape_string($GLOBALS['db'], (string) $billInfo['summary_hash']) . '"
					) AS companions
					INNER JOIN comments
						ON comments.bill_id = companions.id
					LEFT JOIN users
						ON comments.user_id = users.id
					WHERE comments.status="published"
					ORDER BY comments.date_created ASC';
            $result = mysqli_query($GLOBALS['db'], $sql);
            if (mysqli_num_rows($result) > 0) {
                while ($comment = mysqli_fetch_array($result)) {
                    // Clean up the data.
                    $comment = array_map(stripslashes_nullsafe(...), $comment);

                    // Make it safe HTML, in paragraphs.
                    $comment['comment'] = self::html($comment['comment']);

                    // Add this comment to the comments array.
                    $commentTimestamp = $comment['timestamp'];
                    $comments[$commentTimestamp] = $comment;
                }
            }
        }

        // If instructed to retrieve Photosynthesis comments.
        if ($this->config->get_photosynthesis === true) {
            // Get all of this bill's Photosynthesis notes, from public portfolios.
            $sql = 'SELECT users.name, dashboard_bills.date_modified, users.email, users.url,
					dashboard_bills.notes AS comment, dashboard_portfolios.hash,
					dashboard_user_data.organization,
					TIMESTAMPDIFF(SECOND, dashboard_bills.date_modified, CURRENT_TIMESTAMP()) AS seconds_since,
					UNIX_TIMESTAMP(dashboard_bills.date_modified) AS timestamp, users.representative_id
					FROM dashboard_bills
					LEFT JOIN users
						ON dashboard_bills.user_id = users.id
					LEFT JOIN dashboard_portfolios
						ON dashboard_bills.portfolio_id = dashboard_portfolios.id
					LEFT JOIN dashboard_user_data
						ON dashboard_user_data.user_id = users.id
					WHERE dashboard_bills.bill_id=' . $billInfo['id'] . ' AND dashboard_bills.notes IS NOT NULL
					AND dashboard_bills.excluded = "n" AND dashboard_portfolios.public = "y"
					ORDER BY date_modified ASC';
            $result = mysqli_query($GLOBALS['db'], $sql);
            if (mysqli_num_rows($result) > 0) {
                while ($comment = mysqli_fetch_array($result)) {
                    // Clean up the data.
                    $comment = array_map(stripslashes_nullsafe(...), $comment);
                    $comment['comment'] = Portfolio::notes_html($comment['comment']);

                    // Convert $seconds_since to minutes, hours, days, weeks or months.
                    $comment['time_since'] = seconds_to_units($comment['seconds_since']);

                    // Display the organization, if the portfolio is owned by one. Otherwise, display the
                    // user's name.
                    if (!empty($comment['organization'])) {
                        $comment['name'] = $comment['organization'];
                    } else {
                        // Make the user closer to anonymous.
                        $tmp = explode(' ', $comment['name']);
                        if (count($tmp) > 1) {
                            $comment['name'] = $tmp[0] . ' ' . $tmp[1][0] . '.';
                        } else {
                            $comment['name'] = $tmp[0];
                        }
                    }

                    // Mark this as being a Photosynthesis.
                    $comment['type'] = 'photosynthesis';

                    // Add this comment to the comments array.
                    $commentTimestamp = $comment['timestamp'];
                    $comments[$commentTimestamp] = $comment;
                }
            }
        }

        // If any comments have been found, return them.
        if (!empty($comments)) {
            return $comments;
        }

        return false;
    }
}
