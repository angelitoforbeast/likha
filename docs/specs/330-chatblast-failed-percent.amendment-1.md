# 330, amendment 1 - An invalid token stops counting once the page sends again

## Changes
- **Invalid token:** it makes a page Fix now only while no message has been sent after the page's newest token failure. Once one has, the token alone no longer makes it Fix now, and the other status rules apply as usual. Compare the newest updated_at of the token failures with the newest sent_at of the sent messages, using the full stored times. With the same second, the page stays Fix now. If the token failed again after the last sent message, it is Fix now again. A token failure with no sent message in the 3 days stays Fix now.
- **Main error:** while an invalid token makes the page Fix now, its main error is `Token is invalid` with its action, even if another error is more common. Otherwise, the normal main-error rule applies.
- **The list and the JSON:** which pages the old list and needs-setup.json return stays the same, including their token rule. A page that is in the list only because of an old token failure shows its normal status.
- **Percentage:** 9.95% to 9.99% shows as `9.9%`, not `10.0%`, so that 10.0% or more always means the limit is reached.
- **Database load:** the build's query count and the no-extra-load rules stay the same.
- The other rulings in the result are accepted.

## Stories (failing tests first)
- S-330.1.5 edge: 9.95% to 9.99% shows as `9.9%`; 10.0% shows only when the limit is reached.
- S-330.2.7 edge: a token failure and a sent message: sent one second later, in the same second, and before; the token failed again after the last send; a retried row counts by its updated_at; no sent message in the 3 days.
- S-330.2.8 edge: once a message has been sent after the token failure, the other status rules apply as usual, for each status. The old list and the JSON still return these pages.
- S-330.3.4 edge: while the token makes the page Fix now, its main error is `Token is invalid` with its action, even when another error is more common. Otherwise, the normal rule applies.

Update the stories, the result, and any existing test or preview that shows the old rule.

## Also in the result
For the check on the live databases: the SQL of every query of one build, with placeholders, and the index each should use.

## Tests to run
The new tests and the chatblast tests only. The full suite runs later, on the combined branch.
