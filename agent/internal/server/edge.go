package server

import (
	"context"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

// SetWebsiteEdge starts the job that changes the maintenance mode and the page of a stopped
// website in the edge proxy (docs/edge.md).
func (s *Service) SetWebsiteEdge(_ context.Context, r *connect.Request[agentv1.SetWebsiteEdgeRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.SetWebsiteEdge(r.Msg))
}
