<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

/**
 * Three-way merges of what two people saved from the same version: theirs is
 * stored, mine comes in, base is where both started. A field one side left
 * as it was takes the other side's value; a field both changed differently
 * is a conflict, and keeps theirs.
 *
 * A layout merges node by node, by id: each node's parent, its type, each
 * content field and each style property is a field. A node one side removed
 * goes, unless the other side changed it. Siblings keep the order of the
 * side that reordered them; when both did, theirs, with my new nodes placed
 * after the sibling they follow in mine. Menus merge the same way (Merge::tree).
 */
final class Merge
{
    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $mine
     * @param array<string, mixed> $theirs
     * @return array{values: array<string, mixed>, conflicts: list<string>}
     */
    public static function fields(array $base, array $mine, array $theirs): array
    {
        $values = [];
        $conflicts = [];
        foreach (array_keys($theirs + $mine + $base) as $key) {
            $key = (string) $key;
            [$value, $clash] = self::pick($base[$key] ?? null, $mine[$key] ?? null, $theirs[$key] ?? null);
            if ($value !== null) {
                $values[$key] = $value;
            }
            if ($clash) {
                $conflicts[] = $key;
            }
        }

        return ['values' => $values, 'conflicts' => $conflicts];
    }

    /**
     * @param array<mixed> $base
     * @param array<mixed> $mine
     * @param array<mixed> $theirs
     * @return array{document: array{v: int, sections: list<array<string, mixed>>}, conflicts: list<string>} conflicts: node ids
     */
    public static function layout(array $base, array $mine, array $theirs): array
    {
        $merged = self::tree(self::flatten($base), self::flatten($mine), self::flatten($theirs));

        return [
            'document' => ['v' => 1, 'sections' => self::build('', $merged['nodes'], $merged['order'])],
            'conflicts' => $merged['conflicts'],
        ];
    }

    /**
     * Trees given flat: each node's fields by id, its parent among them ('' at the top), and each parent's
     * children in order. Merged as a layout is.
     *
     * @param array{0: array<string, array<string, mixed>>, 1: array<string, list<string>>} $base
     * @param array{0: array<string, array<string, mixed>>, 1: array<string, list<string>>} $mine
     * @param array{0: array<string, array<string, mixed>>, 1: array<string, list<string>>} $theirs
     * @return array{nodes: array<string, array<string, mixed>>, order: array<string, list<string>>, conflicts: list<string>}
     */
    public static function tree(array $base, array $mine, array $theirs): array
    {
        [$baseNodes, $baseOrder] = $base;
        [$mineNodes, $mineOrder] = $mine;
        [$theirNodes, $theirOrder] = $theirs;

        $nodes = [];
        $conflicts = [];
        foreach (array_keys($theirNodes + $mineNodes + $baseNodes) as $id) {
            $id = (string) $id;
            $b = $baseNodes[$id] ?? null;
            $m = $mineNodes[$id] ?? null;
            $t = $theirNodes[$id] ?? null;
            if ($m === null && $t === null) {
                continue;
            }
            if ($b === null) {
                // Added by one side.
                $nodes[$id] = $t ?? $m;
                continue;
            }
            if ($m === null || $t === null) {
                // Removed by one side: it goes, unless the other side changed it. Then theirs decides.
                if (($m ?? $t) !== $b) {
                    $conflicts[] = $id;
                    if ($t !== null) {
                        $nodes[$id] = $t;
                    }
                }
                continue;
            }
            $merged = self::fields($b, $m, $t);
            $nodes[$id] = $merged['values'];
            if ($merged['conflicts'] !== []) {
                $conflicts[] = $id;
            }
        }

        // What the two sides did together that neither did alone. A node whose parent one side removed while
        // the other added something to it: the parent comes back. Nodes each side moved into the other: they
        // go back to where theirs has them.
        do {
            $repaired = false;
            foreach ($nodes as $id => $node) {
                $parent = (string) $node['parent'];
                if ($parent !== '' && !isset($nodes[$parent])) {
                    $nodes[$parent] = $theirNodes[$parent] ?? $mineNodes[$parent] ?? $baseNodes[$parent];
                    $conflicts[] = $parent;
                    $repaired = true;
                } elseif (self::loops((string) $id, $nodes)) {
                    $back = (string) ($theirNodes[$id]['parent'] ?? $baseNodes[$id]['parent'] ?? '');
                    // ponytail: '' cannot happen with what the editor sends; it only ends the loop, and saving refuses the result.
                    $nodes[$id]['parent'] = $back === $parent ? '' : $back;
                    $conflicts[] = (string) $id;
                    $repaired = true;
                }
            }
        } while ($repaired);

        $children = [];
        foreach ($nodes as $id => $node) {
            $children[(string) $node['parent']][] = (string) $id;
        }
        $order = [];
        foreach ($children as $parent => $members) {
            $order[$parent] = self::order($members, $baseOrder[$parent] ?? [], $mineOrder[$parent] ?? [], $theirOrder[$parent] ?? []);
        }

        return ['nodes' => $nodes, 'order' => $order, 'conflicts' => array_values(array_unique($conflicts))];
    }

    /**
     * One field: mine if only I changed it, theirs otherwise; true when both changed it differently.
     *
     * @return array{0: mixed, 1: bool}
     */
    private static function pick(mixed $base, mixed $mine, mixed $theirs): array
    {
        if ($mine === $base || $mine === $theirs) {
            return [$theirs, false];
        }
        if ($theirs === $base) {
            return [$mine, false];
        }

        return [$theirs, true];
    }

    /**
     * Each node as flat fields (parent, type, content.<key>, style.<device>.<property>), and each parent's children in order.
     *
     * @param array<mixed> $document
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, list<string>>}
     */
    private static function flatten(array $document): array
    {
        $nodes = [];
        $order = [];
        $walk = static function (mixed $list, string $parent) use (&$walk, &$nodes, &$order): void {
            foreach (is_array($list) ? $list : [] as $node) {
                if (!is_array($node) || !is_string($node['id'] ?? null)) {
                    continue;
                }
                $id = $node['id'];
                $fields = ['parent' => $parent, 'type' => $node['type'] ?? null];
                foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $key => $value) {
                    $fields['content.' . $key] = $value;
                }
                foreach (is_array($node['style'] ?? null) ? $node['style'] : [] as $device => $properties) {
                    foreach (is_array($properties) ? $properties : [] as $property => $value) {
                        $fields['style.' . $device . '.' . $property] = $value;
                    }
                }
                $nodes[$id] = $fields;
                $order[$parent][] = $id;
                if (array_key_exists('children', $node)) {
                    $order[$id] ??= [];
                    $walk($node['children'], $id);
                }
            }
        };
        $walk($document['sections'] ?? [], '');

        return [$nodes, $order];
    }

    /**
     * Whether following the node's parents leads back to it.
     *
     * @param array<string, array<string, mixed>> $nodes
     */
    private static function loops(string $id, array $nodes): bool
    {
        $seen = [];
        $at = $id;
        while ($at !== '' && isset($nodes[$at]) && !isset($seen[$at])) {
            $seen[$at] = true;
            $at = (string) $nodes[$at]['parent'];
        }

        return $at === $id;
    }

    /**
     * The order of one parent's children.
     *
     * @param list<string> $members the children it has after the merge
     * @param list<string> $base
     * @param list<string> $mine
     * @param list<string> $theirs
     * @return list<string>
     */
    private static function order(array $members, array $base, array $mine, array $theirs): array
    {
        $only = static fn (array $list): array => array_values(array_intersect($list, $members));
        [$base, $mine, $theirs] = [$only($base), $only($mine), $only($theirs)];
        // Reordered or added to; only removing leaves the order as it was.
        $changed = static fn (array $side): bool => array_values(array_intersect($base, $side)) !== $side;
        [$sequence, $other] = $changed($mine) && !$changed($theirs) ? [$mine, $theirs] : [$theirs, $mine];
        foreach ($other as $index => $id) {
            if (in_array($id, $sequence, true)) {
                continue;
            }
            $after = $index === 0 ? false : array_search($other[$index - 1], $sequence, true);
            array_splice($sequence, $after === false ? 0 : $after + 1, 0, [$id]);
        }
        foreach ($members as $id) {
            if (!in_array($id, $sequence, true)) {
                $sequence[] = $id;
            }
        }

        return $sequence;
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, list<string>>         $order
     * @return list<array<string, mixed>>
     */
    private static function build(string $parent, array $nodes, array $order): array
    {
        $built = [];
        foreach ($order[$parent] ?? [] as $id) {
            $fields = $nodes[$id];
            $node = ['id' => $id, 'type' => $fields['type'] ?? null];
            foreach ($fields as $key => $value) {
                if (str_starts_with($key, 'content.')) {
                    $node['content'][substr($key, 8)] = $value;
                } elseif (str_starts_with($key, 'style.')) {
                    [$device, $property] = explode('.', substr($key, 6), 2);
                    $node['style'][$device][$property] = $value;
                }
            }
            if (in_array($fields['type'] ?? null, ['section', 'column'], true)) {
                $node['children'] = self::build($id, $nodes, $order);
            } elseif (isset(Blocks::TYPES[(string) ($fields['type'] ?? '')])) {
                $node['content'] ??= [];
            }
            $built[] = $node;
        }

        return $built;
    }
}
