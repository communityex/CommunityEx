# Similar topics

A discussion can show up to five related topics beneath its replies. While starting a topic, a member can also select a forum, enter a title and optionally add tags, then choose **Check for similar topics**. Each suggested link in the editor opens in a new tab so the draft stays in place. Posting still works with JavaScript disabled.

## Configure suggestions

Open **Administration → Configuration → Search & flood control**. Both controls start enabled. Change either one and choose **Save controls**.

| Control | Effect |
| --- | --- |
| Show similar topics below discussions | Adds the list when a visible discussion has matches. **Require sign-in to search** also hides this list from guests. |
| Let members check for similar topics while composing | Shows the button for new topics. Switching it off also disables the lookup on the server. |

The editor waits for a click. It sends the selected forum, title and tags to your own installation in a form request with the session’s form token. The lookup omits the post body and attachments. It saves no draft and publishes nothing. The search minimum length and the member’s search rate limit apply. Editing the title, tags or forum clears the results.

## Which topics appear

Suggestions stay in the same forum. The current viewer needs access through every parent forum. The editor additionally requires permission to start a topic there. Hidden and pending topics, the current topic and discussions without a visible post are excluded, including for staff.

CommunityEx checks up to 120 recently active topic candidates. It compares title words and complete comma-separated tags, giving priority to exact titles and then to stronger overlaps. Ties favor recent activity. It skips post bodies. An older match can fall outside the window, so use **Search** for a wider investigation.

## Verify the installation

1. Run `php console.php build` after updating. Check that the editor loads `similar-topics.js` from the current installation.
2. On a disposable site, publish two topics with a distinctive shared tag and confirm each links to the other. Hide one and confirm it disappears.
3. As an ordinary member, check a draft with that tag. Change the selected forum and verify that earlier results disappear. Confirm that the draft remains intact after opening a suggestion.
4. Disable each option separately. Check guest visibility with **Require sign-in to search** enabled. Repeat as a member with and without access to a restricted forum.

For automated SQLite and loopback HTTP checks, run `php SimilarTopicsTests.php` with the CLI test dependencies. Use synthetic content for additional checks on the database engine and browser versions you deploy.
