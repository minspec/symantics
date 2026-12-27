package symanticsproof

import "list"

#LookupState: "resolved" | "ambiguous" | "unknown" | "missing"

#Scope: {
	application: string & != ""
	environment: string & != ""
	view:        "source" | "runtime" | "combined"
}

#SemanticKey: {
	domain: string & != ""
	value:  string & != ""
}

#DefinitionOccurrence: {
	occurrence_id: string & != ""
	owner:         string & != ""
	file:          string & != ""
	line:          int & >=1
	ordinal:       int & >=0
}

#Claim: {
	name:                      string & != ""
	scope_kind:                "finite_reviewed_scope"
	statement:                 string & != ""
	counterexample_target_case: string & != ""
}

#LookupCase: {
	id:                                 string & =~"^[a-z0-9_]+$"
	workspace_subpath?:                 string & != ""
	scope:                              #Scope
	key:                                #SemanticKey
	expected_state:                     #LookupState
	expected_definitions:               [...#DefinitionOccurrence]
	expected_definition_gaps:           [...(string & != "")]
	expected_reference_gaps:            [...(string & != "")]
	distinct_original_definition_count: int & >=0 & ==len(expected_definitions)
	distinct_owner_count:               int & >=0 & <=distinct_original_definition_count
	same_owner_multiplicity:            bool
	expected_uniqueness_holds:          bool

	if expected_state == "resolved" {
		distinct_original_definition_count: 1
		expected_definition_gaps:           []
		expected_uniqueness_holds:          true
	}
	if expected_state == "ambiguous" {
		distinct_original_definition_count: >=2
		expected_definition_gaps:           []
		expected_uniqueness_holds:          false
	}
	if expected_state == "unknown" {
		expected_definition_gaps:  list.MinItems(1)
		expected_uniqueness_holds: false
	}
	if expected_state == "missing" {
		distinct_original_definition_count: 0
		expected_definition_gaps:           []
		expected_uniqueness_holds:          false
	}
	if same_owner_multiplicity {
		distinct_original_definition_count: >distinct_owner_count
	}
}

#ProofInventory: {
	version:      int & >=1
	inventory_id: string & != ""
	claim:        #Claim
	cases:        [...#LookupCase] & list.MinItems(1)

	// Enforce unique case IDs across the finite inventory.
	_unique_case_ids: {
		for idx, c in cases {
			(c.id): idx
		}
	}

	// Enforce unique raw occurrence IDs across all declared definition sites.
	_unique_occurrence_ids: {
		for ci, c in cases {
			for di, d in c.expected_definitions {
				(d.occurrence_id): "\(ci):\(di)"
			}
		}
	}

	// Ensure the declared counterexample target case exists in this inventory.
	_counterexample_target_present: _unique_case_ids[claim.counterexample_target_case] & >=0
}

#ProofInventory
