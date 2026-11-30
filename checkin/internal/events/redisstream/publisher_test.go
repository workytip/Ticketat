package redisstream

import (
	"context"
	"encoding/json"
	"sync"
	"testing"
	"time"

	"github.com/workytip/Ticketat/checkin/internal/events"
)

func TestPublishedEventsAreReadBackInOrderWithTheSameEnvelope(t *testing.T) {
	client, opts := setup(t)
	publisher := NewPublisher(client, opts.Stream, 1000)
	sent := []events.Envelope{
		{ID: "a", Type: events.AttendeeCheckedInType, Version: 1, Sequence: 1, OccurredAt: time.Date(2026, 12, 28, 15, 42, 10, 123456000, time.UTC), Payload: json.RawMessage(`{"name":"أحمد علي"}`)},
		{ID: "b", Type: events.AttendeeCheckedInType, Version: 1, Sequence: 2, OccurredAt: time.Date(2026, 12, 28, 15, 42, 11, 0, time.UTC), Payload: json.RawMessage(`{"name":"Mona"}`)},
	}
	for _, e := range sent {
		if err := publisher.Publish(context.Background(), e); err != nil {
			t.Fatal(err)
		}
	}

	var mu sync.Mutex
	var got []events.Envelope
	run(t, client, opts, func(_ context.Context, e events.Envelope) error {
		mu.Lock()
		defer mu.Unlock()
		got = append(got, e)
		return nil
	}, func() bool { mu.Lock(); defer mu.Unlock(); return len(got) == 2 })

	if len(got) != 2 {
		t.Fatalf("got %d events", len(got))
	}
	for i := range sent {
		if got[i].ID != sent[i].ID || got[i].Sequence != sent[i].Sequence || !got[i].OccurredAt.Equal(sent[i].OccurredAt) || string(got[i].Payload) != string(sent[i].Payload) {
			t.Fatalf("event %d: sent %+v, got %+v", i, sent[i], got[i])
		}
	}
	// The API's subscriber reads the "envelope" field of the entry
	entries, _ := client.XRange(context.Background(), opts.Stream, "-", "+").Result()
	if entries[0].Values["type"] != events.AttendeeCheckedInType {
		t.Fatalf("entry %v", entries[0].Values)
	}
}
