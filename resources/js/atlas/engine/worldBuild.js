// Owns the request until its result is published. Later requests inherit any edits
// whose realms the previous request has not yet published.
export function createWorldBuilder({
  prepare,
  publish,
  reportProgress,
  reportDetail,
  fail,
  complete,
}) {
  let active = null;

  async function rebuild({ scope, state, kind, world, rasters, definition }) {
    const request = {
      scope: !world || (active?.scope && active.scope !== scope) ? "all" : scope,
      state: structuredClone(state),
    };
    active = request;
    const isStale = () => active !== request;
    const onProgress = (stage, fraction) => {
      if (isStale()) {
        return;
      }
      const label = stageLabel(definition, stage);
      reportProgress(label + "… " + Math.round((fraction || 0) * 100) + "%", fraction || 0);
    };

    prepare();
    const startedAt = performance.now();
    try {
      const nextWorld =
        request.scope === "all"
          ? await kind.buildWorld(request.state, onProgress, isStale)
          : await kind.rebuildRealm(request.state, world, request.scope, onProgress, isStale);
      if (!nextWorld || isStale()) {
        return false;
      }
      reportProgress("Inking the atlas…");
      const nextRasters = await kind.rasterize(nextWorld, rasters || {}, request.scope, isStale);
      if (!nextRasters || isStale()) {
        return false;
      }
      await kind.carryOver?.(world, nextWorld, isStale);
      if (isStale()) {
        return false;
      }
      request.scope = null;
      publish(nextWorld, nextRasters, performance.now() - startedAt);
      if (kind.afterDisplay) {
        const label = kind.backgroundLabel || "finishing";
        reportDetail(label + "…");
        await kind.afterDisplay(
          nextWorld,
          (fraction) => {
            if (!isStale()) {
              reportDetail(label + "… " + Math.round(fraction * 100) + "%");
            }
          },
          isStale,
        );
        if (isStale()) {
          return false;
        }
        reportDetail("");
      }
      complete();
      return true;
    } catch (error) {
      if (!isStale()) {
        fail(error);
      }
      return false;
    } finally {
      if (!isStale() && request.scope === null) {
        active = null;
      }
    }
  }

  return {
    rebuild,
    cancel: () => {
      active = null;
    },
  };
}

function stageLabel(definition, stage) {
  const view = definition.views.find((candidate) => candidate.id === stage);
  if (view) {
    return "Raising " + (view.title?.toLowerCase() || view.label);
  }
  return stage === "sprites" ? "Shaping islands" : "Generating";
}
