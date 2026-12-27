Feature: Derive meaning from package-authored PHP attributes
  As an agent I can resolve a use without being taught the vocabulary in advance.

  @SYM-03 @cli @lsp @serena @mate
  Scenario: A new vocabulary binds a named argument in a previously unknown domain
    Given an installed fixture package declares "demo.panel" and "demo.icon" with a shared value "checkout"
    And Opens references a panel and a route through two marked constructor parameters
    And the application uses an import alias for Opens and reverses the named arguments
    When I ask for the declaration at the panel argument through the selected public driver
    Then the unique target is CheckoutPanel at the independently recorded source site
    And the icon declaration has no use at that site
    And introducing an unrelated vocabulary needs no modification to the analyzer

  @SYM-04 @cli
  Scenario: An incomplete scan cannot establish absence
    Given a complete declared domain with a use of "Accordion:Item" and no definition
    When I resolve the exact key
    Then I see "missing" with the use preserved
    When a required source explicitly listed in the root manifest disappears and I refresh the analysis
    Then I see "unknown" with a definition gap
    When the source returns with the missing declaration
    Then I see one resolved target on a fresh query without reusing the cached miss

  @SYM-05 @cli
  Scenario: Named routes have distinct sites and reference coverage
    Given two names on one controller method under import prefix "web_" and class prefix "shop_"
    And the vocabulary, a redirect and Twig use "web_shop_show" literally
    And an additional Twig path uses a variable
    When I resolve "web_shop_show" and "web_shop_review"
    Then each has one distinct definition and their literal reference counts are 3 and 0
    And both results retain a dynamic Twig reference gap
    And the analyzer cannot certify a safe rename or an unused route

  @SYM-06 @runtime
  Scenario: Source collisions survive Symfony's effective registration
    Given two same-name declarations at distinct sites in a controlled controller
    And a trusted Symfony application has registered the two routes in a known order
    When I compare source sites with the route collection of that build
    Then source resolution is ambiguous and returns both declaration sites
    And the effective observation has one route matching Symfony's last registration
    And an unsaved edit cannot relabel that observation as the edited build
