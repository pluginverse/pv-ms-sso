@external-sign-in
Feature: Sign in through OneLogin
  Rule: External identity remains subject to destination membership
    @SAML-001
    Scenario: An existing member enters their site through OneLogin
      Given Riley has roles on Northcoast and Ridgeview
      And OneLogin is configured without automatic provisioning
      When Riley requests OneLogin sign-in to Ridgeview
      Then Riley receives access to Ridgeview

    @SAML-002
    Scenario: External authentication does not grant another site role
      Given Casey has a role only on Northcoast
      And OneLogin is configured without automatic provisioning
      When Casey requests OneLogin sign-in to Southmountain
      Then Southmountain refuses access

    @SAML-003
    Scenario: An unknown external account is not created automatically
      Given OneLogin is configured without automatic provisioning
      When Unknown requests OneLogin sign-in to Southmountain
      Then the unknown account is refused

  Rule: Groups at the external provider decide roles on the identity site
    @SAML-004
    Scenario: A person who changes teams gets the roles of the new team
      Given OneLogin is configured without automatic provisioning
      And the OneLogin group "Support" gives the roles "editor, author"
      And Riley has the role "administrator" on the identity site
      When Riley signs in through OneLogin as a member of "Support"
      Then Riley has exactly the roles "editor, author" on the identity site
