package actions

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"path"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The builds of an image from a Dockerfile (docs/container-images.md#builds-from-a-dockerfile).
//
// A deploy gets the code into a new release, as each deploy does. Then the step "Build" runs
// Buildah in the builder image (images/builder), in the gVisor sandbox of the website, as the
// Unix user of the website, with the limits of the website. Buildah builds the Dockerfile of
// the release, and writes the image to an OCI archive in the home directory of the website
// user. The agent loads the archive into the storage of the website user with the name
// "localhost/cf-build:<release ID>", and the website starts from that image with no stop.
//
// Buildah runs as root in the user namespace of the website user. That user is not root on the
// host: it is the website user. The build container has only the capabilities that Buildah
// needs for the files of the image, and only in the user namespace and in the sandbox. The
// storage of Buildah is in the root file system of the container. gVisor keeps that file system
// in a file of the website user, so the disk limit of the website applies, and the file goes
// when the container stops.
//
// The image of a release stays in the storage of the website user while the release stays on
// the server, so that the website can go back to the release with its image. A move to a
// different server sends the image that the website runs, and a staging copy gets a copy of
// it. Git runs in the builder image for each website of the runtime "custom", because its own
// image possibly has no Git and no shell.

const (
	// BuiltImageRepository is the name of the images that the agent builds. Each website user
	// has its own storage, so the images of a website are only in the storage of its user.
	BuiltImageRepository = "localhost/cf-build"

	opBuilderPrepare = "builder.prepare"

	// builtImageArchive is the OCI archive that Buildah writes, in buildFiles.
	builtImageArchive = "image.tar"
	// builderSource is the release in the build container. It is read-only.
	builderSource = "/src"
	// builderOut is the directory of the OCI archive in the build container.
	builderOut = "/out"
)

// builderCapabilities are the capabilities of Buildah in the build container: the changes of
// the owners and of the modes of the files of the image, the user IDs of the RUN lines, and the
// chroot of the isolation "chroot". SETFCAP lets Buildah write the user map of its user
// namespace. The capabilities are only in the user namespace of the website user and in the
// gVisor sandbox (docs/security.md).
var builderCapabilities = []string{"CHOWN", "DAC_OVERRIDE", "FOWNER", "FSETID", "SETFCAP", "SETGID", "SETUID", "SYS_CHROOT"}

// buildScript builds the Dockerfile "$1" with the build context "$2" into the image "$3", and
// writes the image to the OCI archive. The output goes to the standard error, so that the end
// of it is in the error of a build that fails. "host" is the network of the build container,
// which is the network of the sandbox, not of the server.
const buildScript = `set -e
exec 1>&2
buildah bud --network=host --layers=false --file "$1" --tag "$3" "$2"
buildah push --quiet "$3" "oci-archive:` + builderOut + `/` + builtImageArchive + `:$3"`

// imageID is the ID of an image in the storage of Podman.
var imageID = regexp.MustCompile(`^(sha256:)?[0-9a-f]{64}$`)

// builtImageRef gives the name of the image that a deploy builds for a release.
func builtImageRef(releaseID string) string { return BuiltImageRepository + ":" + releaseID }

// isBuiltImage reports whether an image reference is an image that the agent builds.
func isBuiltImage(ref string) bool {
	return strings.HasPrefix(ref, BuiltImageRepository+":") || strings.HasPrefix(ref, BuiltImageRepository+"@")
}

// builtRelease gives the release of a built image, or "" when the reference is not the name of
// a built image.
func builtRelease(ref string) string {
	id, ok := strings.CutPrefix(ref, BuiltImageRepository+":")
	if !ok || validate.ID(id) != nil {
		return ""
	}
	return id
}

// checkBuiltImage checks a website with a built image: the name of the image of a release, the
// runtime "custom", no digest and no sign-in to a registry. The agent never pulls such an image.
func checkBuiltImage(w *agentv1.Website) error {
	if !isBuiltImage(w.GetImage()) {
		return nil
	}
	var errs []error
	if builtRelease(w.GetImage()) == "" {
		errs = append(errs, fmt.Errorf("a built image must have the name %s:<release ID>", BuiltImageRepository))
	}
	if !quadlet.IsCustom(w.GetRuntime()) {
		errs = append(errs, errors.New(`a built image must have the runtime "custom"`))
	}
	if w.GetImageDigest() != "" {
		errs = append(errs, errors.New("a built image has no digest"))
	}
	if w.GetContainerImage() != nil {
		errs = append(errs, errors.New("a built image has no registry"))
	}
	return errors.Join(errs...)
}

// checkImageBuild checks the image build of a deploy. A deploy with no build cannot start the
// website from a built image: its release has no image.
func (d *Deps) checkImageBuild(req *agentv1.DeployRequest) error {
	w, b := req.GetWebsite(), req.GetImageBuild()
	if b == nil {
		if isBuiltImage(w.GetImage()) {
			return errors.New("a deploy with no image build cannot have a built image")
		}
		return nil
	}
	errs := []error{validate.DockerfilePath(b.GetDockerfile()), validate.BuildContext(b.GetContext())}
	if want := builtImageRef(req.GetReleaseId()); w.GetImage() != want {
		errs = append(errs, fmt.Errorf("the image of a deploy with an image build must be %s", want))
	}
	if len(req.GetBuildCommands()) > 0 {
		errs = append(errs, errors.New("a deploy with an image build has no build commands"))
	}
	if d.BuilderImage == "" {
		errs = append(errs, errors.New("this agent has no image builder"))
	}
	return errors.Join(errs...)
}

// checkReleaseImage checks that a built image in a change of the release is the image of that
// release.
func checkReleaseImage(w *agentv1.Website, releaseID string) error {
	if isBuiltImage(w.GetImage()) && builtRelease(w.GetImage()) != releaseID {
		return fmt.Errorf("the image of the release must be %s", builtImageRef(releaseID))
	}
	return nil
}

func (d *Deps) imageBuildRootOps() map[string]gate.Handler {
	return map[string]gate.Handler{
		opBuilderPrepare: none(func(ctx context.Context, _ gate.None) error { return d.prepareBuilder(ctx) }),
	}
}

// prepareBuilder puts the builder image of this agent version in the shared image store, so
// that each website user can start it with no pull. The release signs the image.
func (d *Deps) prepareBuilder(ctx context.Context) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opBuilderPrepare, gate.None{}, nil)
	}
	if d.BuilderImage == "" {
		return errors.New("this agent has no image builder")
	}
	if d.Images == nil {
		return errors.New("this server has no shared image store")
	}
	return d.Images.EnsureService(ctx, d.BuilderImage)
}

// gitImage gives the image in which Git runs for a website: the builder image for a website
// of the runtime "custom", and "" (the image of the website) for each other website. A custom
// image possibly has no Git and no shell. An agent with no builder image uses the image of the
// website, as before.
func (d *Deps) gitImage(ctx context.Context, w *agentv1.Website) (string, error) {
	if !quadlet.IsCustom(w.GetRuntime()) || d.BuilderImage == "" {
		return "", nil
	}
	if err := d.prepareBuilder(ctx); err != nil {
		return "", err
	}
	return d.BuilderImage, nil
}

// ensureBuiltImage checks that the storage of the website user has the built image of the
// website. The agent never pulls a built image.
func (d *Deps) ensureBuiltImage(ctx context.Context, w *agentv1.Website) error {
	if _, err := d.Host.Podman(ctx, w.GetUnixUser(), "image", "exists", w.GetImage()); err != nil {
		return fmt.Errorf("the server does not have the image %s of the release. Deploy the website again", w.GetImage())
	}
	return nil
}

// buildFiles is the directory of the OCI archive of a build. It is in the home directory of
// the website user, so the website and SFTP cannot change it.
func (d *Deps) buildFiles(unixUser string) string {
	return filepath.Join(d.Host.Home(unixUser), ".cf-build")
}

// buildImage builds the image of a release from its Dockerfile, and loads it into the storage
// of the website user. It gives the ID of the image.
func (d *Deps) buildImage(ctx context.Context, w *agentv1.Website, releaseID string, b *agentv1.ImageBuild) (string, error) {
	user := w.GetUnixUser()
	uid, err := d.Host.LookupUID(user)
	if err != nil {
		return "", err
	}
	if err := d.prepareBuilder(ctx); err != nil {
		return "", err
	}
	out := d.buildFiles(user)
	if _, err := d.asUser(ctx, user, "", "rm", "-rf", "--", out); err != nil {
		return "", err
	}
	if _, err := d.asUser(ctx, user, "", "mkdir", "-p", "-m", "0700", "--", out); err != nil {
		return "", err
	}
	defer func() {
		if _, err := d.asUser(context.WithoutCancel(ctx), user, "", "rm", "-rf", "--", out); err != nil {
			slog.Warn("remove the files of an image build", "website", w.GetId(), "err", err)
		}
	}()
	u := d.unit(w, 0, "")
	limit := orDefault(d.BuildLimit, 20*time.Minute)
	ref := builtImageRef(releaseID)
	// systemd stops the unit, and thus the build container, at the time limit, as for the
	// other build containers (buildFor).
	argv := []string{"env", "XDG_RUNTIME_DIR=/run/user/" + strconv.Itoa(uid), "systemd-run", "--user", "--wait", "--collect", "--pipe", "--quiet",
		"-p", "RuntimeMaxSec=" + strconv.Itoa(int(limit.Seconds())), "-p", "KillMode=control-group", "-p", "TimeoutStopSec=15"}
	for _, p := range quadlet.LimitProperties(u.Limits) {
		argv = append(argv, "-p", p)
	}
	argv = append(argv, "--", "podman")
	argv = append(argv, strings.Fields(u.Gvisor.GlobalArgs())...)
	// The root file system is not read-only: it has the storage of Buildah. The image has
	// no volume for the storage (--image-volume=ignore), so the storage stays in the sandbox.
	argv = append(argv, "run", "--rm", "--pull=never", "--network=pasta", "--image-volume=ignore", "--cap-drop=all",
		"--cap-add="+strings.Join(builderCapabilities, ","), "--security-opt=no-new-privileges", "--tmpfs=/tmp", "--env=HOME=/tmp",
		"--volume="+filepath.Join(u.SiteDir, ReleasesDir, releaseID)+":"+builderSource+":ro,Z", "--volume="+out+":"+builderOut+":Z",
		"--workdir="+builderSource, d.BuilderImage, "sh", "-c", buildScript, "sh",
		path.Join(builderSource, b.GetDockerfile()), path.Join(builderSource, b.GetContext()), ref)
	runCtx, cancel := context.WithTimeout(ctx, limit+30*time.Second)
	defer cancel()
	if _, err := d.asUser(runCtx, user, "", argv...); err != nil {
		return "", commandError("the image build failed", err)
	}
	if _, err := d.Host.Podman(ctx, user, "load", "--quiet", "--signature-policy="+d.containerImagePolicy(), "--input="+filepath.Join(out, builtImageArchive)); err != nil {
		return "", fmt.Errorf("load the image of the build: %w", err)
	}
	id, err := d.Host.Podman(ctx, user, "image", "inspect", "--format", "{{.Id}}", ref)
	id = strings.TrimSpace(id)
	if err != nil || !imageID.MatchString(id) {
		return "", fmt.Errorf("the storage does not have the image of the build: %v", err)
	}
	return "sha256:" + strings.TrimPrefix(id, "sha256:"), nil
}

// removeBuiltImages removes the images of releases from the storage of the website user. An
// error does not stop the job: the image only uses disk space.
func (d *Deps) removeBuiltImages(ctx context.Context, unixUser string, releaseIDs []string) {
	for _, id := range releaseIDs {
		if validate.ID(id) != nil {
			continue
		}
		if _, err := d.Host.Podman(ctx, unixUser, "rmi", "--ignore", builtImageRef(id)); err != nil {
			slog.Warn("remove the image of a release", "user", unixUser, "release", id, "err", err)
		}
	}
}

// podmanArgv gives the command of Podman as a website user, as host.Host.Podman runs it.
func (d *Deps) podmanArgv(unixUser string, args ...string) ([]string, error) {
	uid, err := d.Host.LookupUID(unixUser)
	if err != nil {
		return nil, err
	}
	return append([]string{"runuser", "-u", unixUser, "--", "env", "XDG_RUNTIME_DIR=/run/user/" + strconv.Itoa(uid), "podman"}, args...), nil
}

// loadArgs are the Podman arguments that load an OCI archive from the standard input, with the
// signature policy of the images of the customers. The policy of the server refuses the
// archive.
func (d *Deps) loadArgs() []string {
	return []string{"load", "--quiet", "--signature-policy=" + d.containerImagePolicy()}
}

// copyBuiltImage gives the built image of a website to its staging copy (FR-205). The source
// user saves the image and the user of the copy loads it, so root never reads the image.
func (d *Deps) copyBuiltImage(ctx context.Context, fromID, fromUser string, w *agentv1.Website) error {
	ref := w.GetImage()
	if !isBuiltImage(ref) {
		return nil
	}
	src, err := d.State.Get(fromID)
	if err != nil {
		return err
	}
	if src == nil || src.UnixUser != fromUser || src.Website.GetImage() != ref {
		return fmt.Errorf("the source website does not run the image %s", ref)
	}
	save, err := d.podmanArgv(fromUser, "save", "--format", "oci-archive", ref)
	if err != nil {
		return err
	}
	load, err := d.podmanArgv(w.GetUnixUser(), d.loadArgs()...)
	if err != nil {
		return err
	}
	if err := d.Run.Pipe(ctx, save, load); err != nil {
		return fmt.Errorf("copy the image of the website: %w", err)
	}
	return nil
}

// writeBuiltImage writes the built image that a website runs, for a move to a different
// server: the OCI archive from "podman save" as the website user. A website with no built
// image writes nothing.
func (d *Deps) writeBuiltImage(ctx context.Context, w io.Writer, in siteTransferIn) error {
	site, err := d.State.Get(in.WebsiteID)
	if err != nil {
		return err
	}
	if site == nil || site.UnixUser != in.User || !isBuiltImage(site.Website.GetImage()) {
		return nil
	}
	save, err := d.podmanArgv(in.User, "save", "--format", "oci-archive", site.Website.GetImage())
	if err != nil {
		return err
	}
	if err := d.Run.Stream(ctx, nil, w, save[0], save[1:]...); err != nil {
		return fmt.Errorf("send the image of the website: %w", err)
	}
	return nil
}

// readBuiltImage loads the built image of a website that moves to this server, as the website
// user. An empty part is a website with no built image.
func (d *Deps) readBuiltImage(ctx context.Context, r io.Reader, user string) error {
	first := make([]byte, 1)
	n, err := io.ReadFull(r, first)
	if errors.Is(err, io.EOF) {
		return nil
	}
	if err != nil {
		return fmt.Errorf("receive the image of the website: %w", err)
	}
	load, err := d.podmanArgv(user, d.loadArgs()...)
	if err != nil {
		return err
	}
	if err := d.Run.Stream(ctx, io.MultiReader(bytes.NewReader(first[:n]), r), nil, load[0], load[1:]...); err != nil {
		return fmt.Errorf("load the image of the website: %w", err)
	}
	// Podman stops at the end of the archive. The part must also have its last frame.
	if _, err := io.Copy(io.Discard, r); err != nil {
		return fmt.Errorf("receive the image of the website: %w", err)
	}
	return nil
}
