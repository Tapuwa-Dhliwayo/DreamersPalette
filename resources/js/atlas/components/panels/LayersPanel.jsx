import { useAtlas } from "../../hooks/useAtlas.js";
import { useWorld } from "../../hooks/useWorld.js";

export default function LayersPanel() {
  const app = useAtlas("state");
  const world = useWorld();

  return (
    <div id="layers" className="layers">
      {world.layerGroups.map((group) => (
        <fieldset key={group.label} className="layer-group">
          <legend className="panel-h">{group.label}</legend>
          {group.layers.map(([layer, label]) => (
            <label key={layer} className="toggle-row">
              <span>{label}</span>
              <input
                type="checkbox"
                className="toggle"
                data-layer={layer}
                checked={!!app.state.layers[layer]}
                onChange={(event) => app.setLayer(layer, event.target.checked)}
              />
            </label>
          ))}
        </fieldset>
      ))}
    </div>
  );
}
