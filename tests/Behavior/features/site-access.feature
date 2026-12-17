@site-access
Feature: Keep existing site access boundaries
  Background:
    Given both networks trust the same identity site

  Rule: Shared identity does not grant a site role
    @SSO-002
    Scenario: A site-local user cannot enter another mapped site
      Given Casey has a role only on Northcoast
      And Casey has a hub session
      When Casey requests single sign-on to Southmountain
      Then Southmountain refuses access

    @SSO-007
    Scenario: Network membership alone does not grant another site
      Given Alex has roles on Northcoast and Southmountain
      And Alex has a hub session
      When Alex requests single sign-on to CoastExtra
      Then CoastExtra refuses access

  Rule: A person can cross networks only into a member site
    @SSO-003
    Scenario: A member of sites in both networks can reach their destination
      Given Riley has roles on Northcoast and Ridgeview
      And Riley has a hub session
      When Riley requests single sign-on to Ridgeview
      Then Riley receives access to Ridgeview

    @SSO-004
    Scenario: A network-local user cannot enter another network's site
      Given Alex has roles on Northcoast and Southmountain
      And Alex has a hub session
      When Alex requests single sign-on to Ridgeview
      Then Ridgeview refuses access

  Rule: Each network decides who its super admins are
    @SSO-013
    Scenario: A super admin of one network reaches its sites without a role there
      Given Morgan is a super admin of Ridgeview's network only
      And Morgan has a hub session
      When Morgan requests single sign-on to Ridgeview
      Then Morgan receives access to Ridgeview

    @SSO-014
    Scenario: A super admin of the identity site's network has no special access to another network
      Given Alex is a super admin of Northcoast's network only
      And Alex has a hub session
      When Alex requests single sign-on to Ridgeview
      Then Ridgeview refuses access

  Rule: An account that WordPress blocks is blocked for single sign-on
    @SSO-015
    Scenario: A member marked as spam gets no access to another site
      Given Alex has roles on Northcoast and Southmountain
      And Alex has a hub session
      And Alex has been marked as spam
      When Alex requests single sign-on to Southmountain
      Then Southmountain refuses access

  Rule: Destination membership is checked again when the user returns
    @SSO-008
    Scenario: A removed role prevents completion of an already started sign-in
      Given Riley has roles on Northcoast and Ridgeview
      And Riley has a hub session
      And Riley has started single sign-on to Ridgeview
      When Riley loses their Ridgeview role before returning
      Then Ridgeview refuses the issued sign-in

  Rule: The login page asks the identity site before offering single sign-on
    @SSO-010
    Scenario: A signed-in member is recognized before the login form appears
      Given Alex has roles on Northcoast and Southmountain
      And Alex has a hub session
      When the Southmountain login page checks the identity session
      Then Alex receives access to Southmountain

    @SSO-011
    Scenario: A site-local user is shown only the site's own login form
      Given Casey has a role only on Northcoast
      And Casey has a hub session
      When the Southmountain login page checks the identity session
      Then Southmountain offers no single sign-on

    @SSO-012
    Scenario: A visitor without a hub session is never sent to sign in elsewhere
      When the Southmountain login page checks the identity session
      Then Southmountain offers no single sign-on
