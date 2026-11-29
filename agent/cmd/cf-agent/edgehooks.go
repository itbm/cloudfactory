package main

import (
	"context"
	"log/slog"
	"path/filepath"

	"github.com/itbm/cloudfactory/agent/internal/actions"
	"github.com/itbm/cloudfactory/agent/internal/caddy"
	"github.com/itbm/cloudfactory/agent/internal/config"
	"github.com/itbm/cloudfactory/agent/internal/edgehooks"
)

// edgeHooksDir is the directory of the secret of the purge tokens in the data directory. Only
// the worker can open it.
const edgeHooksDir = "edgehooks"

// startEdgeHooks answers the calls of the edge proxy on the private service address
// (docs/edge.md#page-cache). Without its secret, the agent writes no must-use plugin, and the
// websites cannot purge the page cache. The panel can purge it.
func startEdgeHooks(ctx context.Context, cfg config.Config, deps *actions.Deps) {
	key, err := edgehooks.LoadKey(filepath.Join(cfg.DataDir, edgeHooksDir, "key"))
	if err != nil {
		slog.Error("the websites cannot purge the page cache", "err", err)
		return
	}
	deps.CacheToken = func(websiteID string) string { return edgehooks.Token(key, websiteID) }
	hooks := &edgehooks.Server{Addr: caddy.HookAddress, Key: key, Purge: deps.PurgeCache}
	go hooks.Run(ctx)
}
