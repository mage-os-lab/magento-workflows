/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { getStepEdges } from './edges';
import { isDegraded } from './steps';
import type {
  Definition,
  Graph,
  GraphEdge,
  GraphNode,
  MountConfig,
  StepNode,
} from './types';

/**
 * The one "clever" owned piece: definition JSON <-> {nodes, edges}. Rules:
 *   - version gate: schema > known => read-only (never a lossy edit-save);
 *   - nothing outside the schema is preserved (no unknown-field passthrough on
 *     save); the `ui` block belongs to flow/doc.ts;
 *   - the edge model mirrors Definition::getStepEdges exactly.
 */

export const EDGE_KEYS = [
  'next',
  'body',
  'on_true',
  'on_false',
  'on_event',
  'on_timeout',
  'on_approved',
  'on_rejected',
  'default',
] as const;

export function isReadOnly(schema: number, knownSchemaVersion: number): boolean {
  return schema > knownSchemaVersion;
}

/** Definition -> graph. flow/tidy.ts decides where the steps are drawn. */
export function toGraph(definition: Definition, config: MountConfig): Graph {
  const steps = definition.steps ?? {};

  const nodes: GraphNode[] = Object.entries(steps).map(([stepKey, stored]) => {
    // PHP writes empty settings as []. There, "sort" would find a function.
    const step = Array.isArray(stored.config) ? { ...stored, config: {} } : stored;
    return { id: stepKey, data: { step, degraded: isDegraded(step, config.actions) } };
  });

  const edges: GraphEdge[] = [];
  for (const [stepKey, step] of Object.entries(steps)) {
    for (const [edgeName, target] of Object.entries(getStepEdges(step))) {
      if (target !== null && target in steps) {
        edges.push({
          id: `${stepKey}::${edgeName}`,
          source: stepKey,
          target,
          sourceHandle: edgeName,
        });
      }
    }
  }

  return {
    nodes,
    edges,
    schema: definition.schema,
    readOnly: isReadOnly(definition.schema, config.knownSchemaVersion),
    entry: definition.entry ?? null,
  };
}

/**
 * Graph -> definition. Reconstructs each step from its preserved node data,
 * overwriting only the edge fields from the current graph edges. Emits EXACTLY
 * {schema, steps, entry}, the keys the server re-emits; any field the schema
 * does not declare is dropped, never silently carried into a lossy save.
 */
export function toDefinition(graph: Graph): Definition {
  const outgoing = new Map<string, GraphEdge[]>();
  for (const e of graph.edges) {
    const list = outgoing.get(e.source) ?? [];
    list.push(e);
    outgoing.set(e.source, list);
  }

  const steps: Record<string, StepNode> = {};
  for (const node of graph.nodes) {
    steps[node.id] = rebuildStep(node.data.step, outgoing.get(node.id) ?? []);
  }

  return { schema: requiredSchema(graph), entry: graph.entry, steps };
}

/** Newer step types need a newer document version. */
const SCHEMA_OF: Partial<Record<string, number>> = { wait: 2, switch: 3, approval: 4, foreach: 5 };

function requiredSchema(graph: Graph): number {
  return graph.nodes.reduce(
    (schema, n) => Math.max(schema, SCHEMA_OF[n.data.step.type] ?? 1),
    graph.schema,
  );
}

/** The step as it's stored: where it leads to comes from the lines, everything else stays as it is. */
function rebuildStep(original: StepNode, edges: GraphEdge[]): StepNode {
  const step: StepNode = structuredClone(original);
  const byHandle = new Map(edges.map((e) => [e.sourceHandle, e.target]));

  // Simple + branch + wait + approval + switch-default edges.
  for (const key of EDGE_KEYS) {
    if (key in step || byHandle.has(key)) {
      const target = byHandle.get(key);
      if (target !== undefined) {
        step[key] = target;
      } else if (originalHadEdge(original, key)) {
        // The edge existed in the source and still has no target -> keep null.
        step[key] = null;
      }
    }
  }

  // Switch case targets. A switch step's conditions live on its CASES; a
  // step-level conditions_serialized there is dead weight the executor never
  // reads (Executor reads cases[] only) and the schema rejects (`switchStep` is
  // additionalProperties:false), so a stray key from an older editor build — or
  // a hand-edited definition — is dropped on the way out rather than posted
  // into a save that would fail validation.
  if (step.type === 'switch') {
    delete step.conditions_serialized;
  }
  if (step.type === 'switch' && Array.isArray(step.cases)) {
    step.cases = step.cases.map((c) => {
      const target = byHandle.get(`case:${c.key}`);
      // An edge that was removed must not come back from the stored case
      return target === undefined && (c.next ?? null) === null ? c : { ...c, next: target ?? null };
    });
  }

  return step;
}

function originalHadEdge(step: StepNode, key: string): boolean {
  return Object.prototype.hasOwnProperty.call(step, key);
}
