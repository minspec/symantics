Feature: Distinguish discovery, obligations and verification
  As a reviewer I can audit a result without relying on a model's judgment.

  @SYM-15 @search
  Scenario: Similarity helps locate a consumer without inventing a relationship
    Given a hand-labelled query corpus containing real Demo relationships and a plausible unrelated subscriber
    When I compare lexical, vector, hybrid and hybrid plus graph retrieval on the same revision
    Then the report contains ranked IDs, costs and independently computed relevance measures for every arm
    And a highly ranked unrelated candidate does not become a resolved edge
    And disabling embeddings preserves exact resolution and explains the missing capability

  @SYM-16 @proof
  Scenario: A checkable model preserves declaration multiplicity
    Given independently labelled complete, duplicate and incomplete lookup records
    When the inventory is validated and the bounded uniqueness claim is checked and replayed
    Then each supported resolved record has exactly one distinct original definition and no definition gap
    And grouping the two same-owner declarations into one target produces a rejected counterexample
    And missing checker evidence cannot produce a checked claim

  @SYM-17 @runtime
  Scenario: A test link survives a wrong redirect
    Given a declared checkout obligation and a test that references it
    When only the route argument of the controller redirect changes to the review page
    Then the obligation still resolves and the HTTP status remains 302
    And an independent comparison with the expected checkout Location fails for the changed destination
    And Symantics keeps declaration, observed result and proof status distinct

  @SYM-18 @audit
  Scenario: A green summary cannot hide a missing experience
    Given an independent miniature execution plan with a passing set of synthetic raw records
    When I separately omit, duplicate, skip or misattribute one execution
    Then the independent verifier rejects each set with the offending identity
    And it rejects a fault run that fails at an unrelated assertion
    And the original complete run still passes
