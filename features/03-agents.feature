Feature: Query a changing workspace through real tools
  As an agent I can distinguish fresh observations from obsolete or unavailable answers.

  @SYM-07 @cli @lsp @serena
  Scenario: A grammar edit moves a reference while the call site is untouched
    Given the installed checkout panel and icon vocabulary and its disk snapshot
    When I change only the Opens parameter marker from "demo.panel" to "demo.icon" in a buffer
    Then the same checkout use navigates to CheckoutIcon and disappears from CheckoutPanel references
    And the freshness check required by that driver rejects the obsolete answer
    When I discard the buffer
    Then navigation returns to CheckoutPanel and all fixture source files retain their original bytes

  @SYM-08 @lsp
  Scenario: Recover from an incomplete edit in one running language server
    Given a CRLF document with a non-BMP character before two same-line uses
    When I request hover, definition, references and completion in the negotiated encoding
    Then positions distinguish both occurrences and completions respect the bound domain
    When I leave the declaration syntactically incomplete
    Then the current diagnostics expose uncertainty and stale navigation is withheld
    When I repair the declaration and close the document
    Then obsolete diagnostics clear and navigation agrees with the disk view in the same process

  @SYM-09 @cli @serena
  Scenario: A broken or untrusted application does not own analysis
    Given a workspace with a project autoload canary and a kernel that fails to boot
    When the host denies execution of project code
    Then no project process or autoload canary runs
    And the host refuses any request to launch the project-local executable
    When I query the same source through that driver using a host-installed isolated analyzer
    Then that driver resolves the static panel and reports unavailable runtime evidence
    And neither discovery nor a workspace setting grants execution permission

  @SYM-10 @cli @serena
  Scenario: A second workspace cannot inherit the first answer
    Given two application roots with identical relative paths and different targets for the same key
    When I query both roots and send the first snapshot to the second root
    Then each normal query belongs to its own application and resolves its own target
    And the mismatched request cannot return an actionable answer
    And returning to the first root restores its own view
