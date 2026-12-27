Feature: Explain a working Symfony application across languages
  As a maintainer I can ask what breaks before accepting a change to a template or rule.

  @SYM-11 @mail
  Scenario: A notification reaches the exact comment
    Given the pinned Symfony Demo in English with a local test mail transport
    When a signed-in reader comments on a different author's post
    Then a single notification to that author links to exactly the new comment's row
    And Symantics explains the dispatch, subscriber, URL, translation and Twig target with source sites
    And it distinguishes the registered subscriber from observed execution

  @SYM-12 @mail
  Scenario: Changing only the anchor breaks the email destination
    Given a clean successful notification journey
    When the fixture changes only the Twig anchor prefix from "comment_" to "reply_"
    Then the POST still redirects and the new text still appears
    And the captured link no longer targets that row
    And Symantics reports the two incompatible fragment constructions with both locations
    When I restore the template and refresh
    Then the link reaches the new comment and the mismatch disappears

  @SYM-13 @browser
  Scenario: A live search crosses the two-character threshold
    Given the installed Demo search page in a real browser with JavaScript
    When I type "lorem" then "l" then "lo" waiting for each live update
    Then the page shows the known post, explicit no results and a matching post respectively without navigation
    And Symantics connects the Twig input, LiveProp, getter and repository filter
    And the reported inclusive minimum is two characters with a source location

  @SYM-14 @browser
  Scenario: The underlying rule changes without changing the user interface
    Given the verified two-character experience
    When the fixture changes the minimum term length from two to three
    Then "lo" yields no results, "lor" matches and "lorem" still finds the known post
    And a fresh Symantics query identifies the inclusive minimum of three and the affected component
    And the previous two-character explanation cannot be reused as current
    When I restore the repository rule and refresh the running application
    Then the two-character match and the two-character explanation both return
