package gatepass

import (
	"encoding/json"
	"errors"
	"os"
	"testing"
	"time"
)

// The shared contract (contracts/gate-passes-v1.json): the API signs these tokens
// (GatePassContractTest), this service must accept exactly the valid ones.
func TestFollowsTheSharedContract(t *testing.T) {
	data, err := os.ReadFile("../../../contracts/gate-passes-v1.json")
	if err != nil {
		t.Fatal(err)
	}
	var contract struct {
		PublicKey string `json:"publicKey"`
		Cases     []struct {
			Name  string `json:"name"`
			Token string `json:"token"`
			Now   int64  `json:"now"`
			Valid bool   `json:"valid"`
			Pass  struct {
				ScannerType    string `json:"scannerType"`
				ScannerID      string `json:"scannerId"`
				ScannerName    string `json:"scannerName"`
				OrganizationID int64  `json:"organizationId"`
				EventID        int64  `json:"eventId"`
				ExpiresAt      int64  `json:"expiresAt"`
			} `json:"pass"`
		} `json:"cases"`
	}
	if err := json.Unmarshal(data, &contract); err != nil {
		t.Fatal(err)
	}
	verifier, err := NewVerifier(contract.PublicKey)
	if err != nil {
		t.Fatal(err)
	}

	for _, tc := range contract.Cases {
		t.Run(tc.Name, func(t *testing.T) {
			pass, err := verifier.Verify(tc.Token, time.Unix(tc.Now, 0))
			if !tc.Valid {
				if !errors.Is(err, ErrInvalid) {
					t.Fatalf("accepted an invalid pass: %+v", pass)
				}
				return
			}
			want := Pass{tc.Pass.ScannerType, tc.Pass.ScannerID, tc.Pass.ScannerName, tc.Pass.OrganizationID, tc.Pass.EventID, time.Unix(tc.Pass.ExpiresAt, 0).UTC()}
			if err != nil || pass != want {
				t.Fatalf("want %+v, got %+v (%v)", want, pass, err)
			}
		})
	}
}

func TestRefusesABadPublicKey(t *testing.T) {
	for _, key := range []string{"", "not base64!", "c2hvcnQ="} {
		if _, err := NewVerifier(key); err == nil {
			t.Errorf("accepted %q", key)
		}
	}
}
