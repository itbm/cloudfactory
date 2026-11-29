package logship

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/sitelogs"
)

const userAgent = "cloudfactory-agent"

// options are the limits of the shippers. The tests use smaller values.
type options struct {
	// queue is the number of entries that wait for one destination.
	queue int
	// batchEntries, batchBytes and batchWait end a batch: the first one that the batch gets to.
	batchEntries, batchBytes int
	batchWait                time.Duration
	// minBackoff and maxBackoff are the times between two attempts after a failure.
	minBackoff, maxBackoff time.Duration
}

var defaultOptions = options{
	queue:        10000,
	batchEntries: 500,
	batchBytes:   1 << 20,
	batchWait:    time.Second,
	minBackoff:   time.Second,
	maxBackoff:   time.Minute,
}

// siteInfo is the website of the entries, for the labels and the fields of each destination.
type siteInfo struct {
	websiteID, websiteName, hostname string
}

// label gives the name of the website, or its ID.
func (s siteInfo) label() string {
	if s.websiteName != "" {
		return s.websiteName
	}
	return s.websiteID
}

// sender sends one batch to a destination. The shipper calls it from one goroutine.
type sender interface {
	send(ctx context.Context, batch []Entry) error
	close()
}

func newSender(f *Forwarder, site siteInfo) (sender, error) {
	switch f.Kind {
	case KindSyslog:
		return newSyslogSender(f, site)
	case KindLoki:
		return newLokiSender(f, site), nil
	case KindHTTP:
		return newHTTPSender(f, site), nil
	}
	return nil, fmt.Errorf("the kind of log forwarder %q is not valid", f.Kind)
}

// statusError is the answer of an HTTP destination that is not a success.
type statusError struct {
	code int
	body string
}

func (e *statusError) Error() string {
	if e.body == "" {
		return fmt.Sprintf("the destination answered with the status %d", e.code)
	}
	return fmt.Sprintf("the destination answered with the status %d: %s", e.code, e.body)
}

// refused reports whether the destination refused the entries: a second attempt gets the same
// answer. The statuses 408 and 429 are temporary.
func refused(err error) bool {
	var se *statusError
	return errors.As(err, &se) && se.code >= 400 && se.code < 500 && se.code != http.StatusRequestTimeout && se.code != http.StatusTooManyRequests
}

// post sends a request and reads the status of the answer.
func post(client *http.Client, req *http.Request) error {
	resp, err := client.Do(req)
	if err != nil {
		var ue *url.Error
		if errors.As(err, &ue) {
			// The URL can have a query, so the error does not show it.
			return ue.Err
		}
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 200 && resp.StatusCode < 300 {
		_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 64<<10))
		return nil
	}
	b, _ := io.ReadAll(io.LimitReader(resp.Body, 200))
	return &statusError{code: resp.StatusCode, body: strings.TrimSpace(sitelogs.Clean(string(b)))}
}

// errorText gives an error for people: one line of at most 300 characters, with no credential.
func errorText(err error, secrets []string) string {
	var ne net.Error
	text := err.Error()
	if errors.As(err, &ne) && ne.Timeout() {
		text = "the destination did not answer in time: " + text
	}
	for _, s := range secrets {
		text = strings.ReplaceAll(text, s, "***")
	}
	text = strings.Join(strings.Fields(sitelogs.Clean(text)), " ")
	if len(text) > 300 {
		text = strings.ToValidUTF8(text[:300], "") + "…"
	}
	return text
}

// shipper sends the entries of one forwarder. It has its own queue and its own goroutine.
type shipper struct {
	fwd    Forwarder
	site   siteInfo
	opts   options
	queue  chan Entry
	sender sender
	cancel context.CancelFunc
	done   chan struct{}

	sent, dropped atomic.Int64
	mu            sync.Mutex
	lastError     string
	lastSentAt    time.Time
}

func startShipper(parent context.Context, f Forwarder, site siteInfo, opts options) (*shipper, error) {
	snd, err := newSender(&f, site)
	if err != nil {
		return nil, err
	}
	ctx, cancel := context.WithCancel(parent)
	s := &shipper{fwd: f, site: site, opts: opts, queue: make(chan Entry, opts.queue), sender: snd, cancel: cancel, done: make(chan struct{})}
	go s.run(ctx)
	return s, nil
}

// offer puts an entry in the queue. It never waits: when the queue is full, it drops the entry.
func (s *shipper) offer(e Entry) {
	select {
	case s.queue <- e:
	default:
		s.dropped.Add(1)
	}
}

// stop stops the shipper and waits for its end. The entries in the queue go.
func (s *shipper) stop() {
	s.cancel()
	<-s.done
}

func (s *shipper) state() State {
	s.mu.Lock()
	defer s.mu.Unlock()
	return State{ID: s.fwd.ID, Sent: s.sent.Load(), Dropped: s.dropped.Load(), LastError: s.lastError, LastSentAt: s.lastSentAt}
}

func (s *shipper) run(ctx context.Context) {
	defer close(s.done)
	defer s.sender.close()
	batch := make([]Entry, 0, s.opts.batchEntries)
	size := 0
	wait := time.NewTimer(time.Hour)
	wait.Stop()
	backoff := s.opts.minBackoff
	for {
		full := false
		select {
		case <-ctx.Done():
			return
		case e := <-s.queue:
			if len(batch) == 0 {
				wait.Reset(s.opts.batchWait)
			}
			batch = append(batch, e)
			size += e.size()
			full = len(batch) >= s.opts.batchEntries || size >= s.opts.batchBytes
			if !full {
				continue
			}
			wait.Stop()
		case <-wait.C:
		}
		if len(batch) == 0 {
			continue
		}
		if !s.flush(ctx, batch, &backoff) {
			return
		}
		batch, size = batch[:0], 0
	}
}

// flush sends a batch. After a failure, it waits and tries again, with a longer time after
// each failure, while the queue takes new entries until it is full. A batch that the
// destination refused goes. flush is false when ctx ended.
func (s *shipper) flush(ctx context.Context, batch []Entry, backoff *time.Duration) bool {
	for {
		sctx, cancel := context.WithTimeout(ctx, sendTimeout)
		err := s.sender.send(sctx, batch)
		cancel()
		if ctx.Err() != nil {
			return false
		}
		if err == nil {
			s.sent.Add(int64(len(batch)))
			s.mu.Lock()
			s.lastError, s.lastSentAt = "", time.Now().UTC()
			s.mu.Unlock()
			*backoff = s.opts.minBackoff
			return true
		}
		s.mu.Lock()
		s.lastError = errorText(err, s.fwd.Credentials.secrets())
		s.mu.Unlock()
		gone := refused(err)
		if gone {
			s.dropped.Add(int64(len(batch)))
		}
		t := time.NewTimer(*backoff)
		select {
		case <-ctx.Done():
			t.Stop()
			return false
		case <-t.C:
		}
		*backoff = min(*backoff*2, s.opts.maxBackoff)
		if gone {
			return true
		}
	}
}
