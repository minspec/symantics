Feature: Install Symantics in an existing application
  As a Symfony maintainer I can add development intelligence without changing my production application.

  @SYM-01 @install
  Scenario: Flex registers a usable development bundle and removal is clean
    Given a working locked Symfony 8.2 skeleton with Flex and no Twig
    And I have recorded its bundles, project settings, agent instructions and working response
    When I require only the Symantics bundle as a development dependency from packaged artifacts
    Then discovery works with defaults and the bundle is active in dev and test only
    And source analysis reports Twig unavailable without preventing PHP queries
    And agent instructions, editor settings and trust grants are unchanged
    When I remove the development bundle
    Then the original request works without orphaned registration or configuration

  @SYM-02 @install
  Scenario: A production consumer can still instantiate the two markers
    Given an application that directly requires the attributes package for a public vocabulary
    And the application has installed the Symantics development bundle
    When I install its resulting lockfiles and project configuration in a clean production checkout without dev dependencies
    Then the application boots and serves the baseline request
    And reflection can instantiate both markers on the vocabulary parameters
    And the analyzer, development bundle and their executable are absent
