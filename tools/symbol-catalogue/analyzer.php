<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tools/symbol-catalogue/analyzer.php
 * Module Type: Development Tool
 * Purpose: Extract PHP declarations and reference evidence from syntax trees.
 * Responsibilities: Preserve declaration identities and classify syntax without running source.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Tools\SymbolCatalogue;

use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;

/** Extract one file's declarations and reference evidence. */
final class Analyzer
{
    /** @var array<string,array<string,mixed>> Declarations keyed by occurrence identity. */
    public array $symbols = [];

    /** @var list<array<string,mixed>> Reference evidence in source order. */
    public array $references = [];

    /** @var array<string,array<int,list<array{path:string,line:int,byte_offset:int}>>> Invoked parameter positions by declaration occurrence. */
    public array $invokedParameters = [];

    /** @var array<int,array<int,array{names:list<string>,space:string}>> Callable arguments by reference offset and parameter position. */
    public array $callableArguments = [];

    /** @var array<string,array<string,list<array{names:list<string>,space:string,line:int}>>> Reviewed registry callables by qualified producer and field. */
    public array $registryValues = [];

    /** @var array<int,array{producer:string,field:string}> Reviewed registry projections by invocation reference offset. */
    public array $registryDispatch = [];

    /** @var array<string,array{class:string,nullable:bool}> Native named object returns by function occurrence. */
    public array $functionReturns = [];

    /** @var array<int,array{names:list<string>,method:string,nullsafe:bool,scope:?string}> Direct factory receivers by method reference offset. */
    public array $factoryReceivers = [];

    /** @var array<string,array<string,list<array{type:?array{class:string,nullable:bool},private:bool,line:int}>>> Property declarations by class occurrence and case-sensitive name. */
    public array $properties = [];

    /** @var array<int,array{property:string,method:string,nullsafe:bool,scope:string}> Direct property receivers by method reference offset. */
    public array $propertyReceivers = [];

    /** @var array<string,Node\FunctionLike> Lexical owners containing dynamic calls. */
    private array $functionNodes = [];

    /** @var array<string,list<Node\Expr\Assign>> Assignments by lexical owner. */
    private array $assignments = [];

    /** @var array<string,array<string,list<int>>> Invocation offsets by lexical owner and variable. */
    private array $variableCalls = [];

    /** Manage the source and ownership of one syntax tree.
     * @param string $path Repository-relative file.
     * @param string $source File bytes.
     * @return void
     */
    public function __construct(private string $path, private string $source)
    {
    }

    /** Return original syntax for an AST node.
     * @param Node $node Node with source offsets.
     * @return string Exact source spelling.
     */
    private function spelling(Node $node): string
    {
        return substr($this->source, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
    }

    /** Record a source occurrence.
     * @param string $kind Declaration category.
     * @param string $name Qualified spelling.
     * @param string $namespace Lexical namespace.
     * @param string|null $type Owning type.
     * @param Node|null $node Declaring syntax or null for a file owner.
     * @param bool $conditional Whether syntax is nested under executable control.
     * @return string Occurrence identity.
     */
    private function declareSymbol(
        string $kind,
        string $name,
        string $namespace,
        ?string $type,
        ?Node $node,
        bool $conditional
    ): string {
        $line = $node?->getStartLine() ?? 1;
        $id = $kind . ':' . $name . '@' . $this->path . ':' . ($node?->getStartFilePos() ?? 0);
        $doc = $node?->getDocComment()?->getText();
        preg_match_all('/@throws\s+(\S+)/', $doc ?? '', $throws);
        $flags = $node->flags ?? 0;
        $modifiers = [];
        foreach (['PUBLIC', 'PROTECTED', 'PRIVATE', 'STATIC', 'ABSTRACT', 'FINAL', 'READONLY'] as $modifier) {
            if ($flags & constant('PhpParser\\Modifiers::' . $modifier)) {
                $modifiers[] = strtolower($modifier);
            }
        }
        $parameters = null;
        $returnType = null;
        $signature = null;
        if ($node instanceof Node\FunctionLike) {
            $parameters = [];
            foreach ($node->getParams() as $parameter) {
                $parameters[] = [
                    'name' => $parameter->var->name,
                    'type' => $parameter->type === null ? null : $this->spelling($parameter->type),
                    'default' => $parameter->default === null ? null : $this->spelling($parameter->default),
                    'by_reference' => $parameter->byRef,
                    'variadic' => $parameter->variadic,
                ];
            }
            $returnType = $node->getReturnType();
            $returnType = $returnType === null ? null : $this->spelling($returnType);
            $printer = new Standard();
            $signature = ($modifiers ? implode(' ', $modifiers) . ' ' : '') . $name . '('
                . implode(', ', array_map(static fn (Node\Param $p): string => $printer->prettyPrint([$p]), $node->getParams()))
                . ')' . ($returnType === null ? '' : ': ' . $returnType);
        }
        $this->symbols[$id] = [
            'id' => $id,
            'origin' => $node === null ? 'inferred_file_owner' : 'source_declaration',
            'name' => $name,
            'kind' => $kind,
            'namespace' => $namespace,
            'owner_type' => $type,
            'path' => $this->path,
            'line' => $line,
            'end_line' => $node?->getEndLine() ?? substr_count($this->source, "\n") + 1,
            'visibility' => $type === null ? null : ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\ClassConst
                ? ($node->isPrivate() ? 'private' : ($node->isProtected() ? 'protected' : 'public')) : null),
            'modifiers' => $modifiers,
            'parameters' => $parameters,
            'return_type' => $returnType,
            'signature' => $signature,
            'phpdoc' => $doc,
            'documented_exceptions' => $throws[1],
            'conditional' => $conditional,
            'relationships' => [],
            'source_contexts' => sourceContexts($this->path),
        ];
        return $id;
    }

    /** Add one typed reference with its lexical target candidates.
     * @param string $owner Origin occurrence identity.
     * @param Node $site Reference site.
     * @param string $kind Relationship category.
     * @param list<string> $names Ordered target candidates in the relevant PHP symbol space.
     * @param string $space Symbol space.
     * @param string|null $reason Reason for unresolved dispatch.
     * @return void
     */
    private function reference(string $owner, Node $site, string $kind, array $names, string $space, ?string $reason = null): void
    {
        $this->references[] = [
            'caller' => $owner, 'path' => $this->path, 'line' => $site->getStartLine(), 'byte_offset' => $site->getStartFilePos(),
            'kind' => $kind, 'names' => $names, 'space' => $space, 'reason' => $reason,
            'evidence' => $reason === null ? null : strtok($this->spelling($site), "\r\n"),
        ];
    }

    /** Interpret a first-class callable or simple registration argument.
     * @param string $owner Origin occurrence.
     * @param Node\Expr $expression Callable syntax.
     * @param string|null $type Lexical class.
     * @param string|null $parent Lexical parent.
     * @return void
     */
    private function callable(string $owner, Node\Expr $expression, ?string $type, ?string $parent): void
    {
        $target = $this->callableTarget($expression, $type, $parent);
        $this->reference($owner, $expression, 'callable_registration', $target['names'] ?? [],
            $target['space'] ?? 'function', $target === null ? 'runtime_callback' : null);
    }

    /** Read a statically identifiable callable without assuming execution.
     * @param Node\Expr $expression Callable syntax.
     * @param string|null $type Lexical class.
     * @param string|null $parent Lexical parent.
     * @return array{names:list<string>,space:string}|null Static target or unknown.
     */
    private function callableTarget(Node\Expr $expression, ?string $type, ?string $parent): ?array
    {
        $name = null;
        if ($expression instanceof Node\Scalar\String_) {
            $name = ltrim($expression->value, '\\');
        } elseif ($expression instanceof Node\Expr\Array_ && count($expression->items) === 2) {
            [$receiver, $method] = $expression->items;
            $class = $receiver?->value;
            $value = $method?->value;
            $resolved = $class instanceof Node\Expr\ClassConstFetch && $class->name instanceof Node\Identifier
                && strtolower($class->name->name) === 'class'
                ? $this->receiver($class->class, $type, $parent, []) : null;
            if ($value instanceof Node\Scalar\String_ && $resolved !== null) {
                $name = $resolved . '::' . $value->value;
            }
        }
        if ($expression instanceof Node\Expr\FuncCall && $expression->isFirstClassCallable() && $expression->name instanceof Node\Name) {
            $name = $expression->name->toString();
        }
        if ($expression instanceof Node\Expr\Closure || $expression instanceof Node\Expr\ArrowFunction) {
            return ['names' => [(string) $expression->getStartFilePos()], 'space' => 'closure'];
        }
        return $name === null || $name === '' ? null : [
            'names' => [$name],
            'space' => str_contains($name, '::') ? 'method' : 'function',
        ];
    }

    /** Find invocation sites for stable parameters or single straight-line callable assignments.
     * @return void
     */
    private function analyzeDynamicCalls(): void
    {
        $finder = new \PhpParser\NodeFinder();
        foreach ($this->variableCalls as $owner => $variables) {
            $function = $this->functionNodes[$owner] ?? null;
            if ($function === null) {
                continue;
            }
            $uses = [];
            foreach ($finder->findInstanceOf($function, Node\Expr\Variable::class) as $variable) {
                if (!is_string($variable->name)) {
                    continue 2;
                }
                $uses[$variable->name] = ($uses[$variable->name] ?? 0) + 1;
            }
            if ($finder->findFirstInstanceOf($function, Node\Expr\Eval_::class) !== null
                || $finder->findFirstInstanceOf($function, Node\Stmt\Global_::class) !== null
                || $finder->findFirstInstanceOf($function, Node\Expr\Include_::class) !== null
                || $finder->findFirstInstanceOf($function, Node\Stmt\Goto_::class) !== null) {
                continue;
            }
            foreach ($function->getParams() as $position => $param) {
                $name = $param->var->name;
                $offsets = $variables[$name] ?? [];
                if (!$offsets || $param->byRef || $param->variadic || $uses[$name] !== count($offsets) + 1) {
                    continue;
                }
                foreach ($offsets as $offset) {
                    $edge = $this->references[$offset];
                    $this->invokedParameters[$owner][$position][] = array_intersect_key(
                        $edge, array_flip(['path', 'line', 'byte_offset'])
                    );
                }
            }
            foreach ($function->getStmts() ?? [] as $statement) {
                $assign = $statement instanceof Node\Stmt\Expression ? $statement->expr : null;
                if (!$assign instanceof Node\Expr\Assign || !$assign->var instanceof Node\Expr\Variable
                    || !is_string($assign->var->name)) {
                    continue;
                }
                $name = $assign->var->name;
                $offsets = $variables[$name] ?? [];
                if (!$offsets || $uses[$name] !== count($offsets) + 1) {
                    continue;
                }
                $target = $this->callableTarget($assign->expr, null, null);
                if ($target === null) {
                    continue;
                }
                foreach ($offsets as $offset) {
                    if ($this->references[$offset]['byte_offset'] > $assign->getEndFilePos()) {
                        $this->references[$offset] = array_replace($this->references[$offset], $target, [
                            'reason' => null, 'evidence' => 'Single local assignment at line ' . $assign->getStartLine(),
                        ]);
                    }
                }
            }
            $this->retainCallableAlternatives($owner, $variables);
            $this->maintenanceDispatch($owner, $function, $variables, $finder);
        }
    }

    /** Preserve visible assignments as evidence when an invocation remains dynamic.
     * @param string $owner Lexical declaration occurrence.
     * @param array<string,list<int>> $variables Invocation offsets by variable name.
     * @return void
     */
    private function retainCallableAlternatives(string $owner, array $variables): void
    {
        $alternatives = [];
        foreach ($this->assignments[$owner] ?? [] as $assign) {
            if (!$assign->var instanceof Node\Expr\Variable || !is_string($assign->var->name)
                || !isset($variables[$assign->var->name])) {
                continue;
            }
            $target = $this->callableTarget($assign->expr, null, null);
            if ($target !== null) {
                $alternatives[$assign->var->name][] = $target + ['line' => $assign->getStartLine()];
            }
        }
        foreach ($alternatives as $name => $assignments) {
            foreach ($variables[$name] as $offset) {
                if ($this->references[$offset]['reason'] !== null) {
                    $this->references[$offset]['visible_callable_assignments'] = $assignments;
                }
            }
        }
    }

    /** Recognize the reviewed Maintenance Center registry projections for analysis and execution.
     * @param string $owner Lexical caller occurrence.
     * @param Node\FunctionLike $function Dispatch declaration.
     * @param array<string,list<int>> $variables Invocation offsets by variable name.
     * @param \PhpParser\NodeFinder $finder AST node search.
     * @return void
     */
    private function maintenanceDispatch(string $owner, Node\FunctionLike $function, array $variables, \PhpParser\NodeFinder $finder): void
    {
        $field = match ([$this->path, $this->symbols[$owner]['name']]) {
            ['app/services/maintenance_center/analysis.php', 'Gallery\\Services\\maintenance_center_analysis_step_unlocked'] => 'analyzer',
            ['app/services/maintenance_center/execution.php', 'Gallery\\Services\\maintenance_center_execution_step_unlocked'] => 'executor',
            default => null,
        };
        if ($field === null) {
            return;
        }
        $writes = $finder->find($function, static fn (Node $node): bool =>
            ($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignRef || $node instanceof Node\Expr\AssignOp)
                && $node->var instanceof Node\Expr\Variable
                && in_array($node->var->name, ['registry', 'task', $field], true)
        );
        // Retain the dynamic edge whenever the reviewed projection changes.
        $required = [
            '$registry = maintenance_center_task_registry()',
            '$task = $registry[$key] ?? null',
            sprintf('$%1$s = (string) ($task[\'%1$s\'] ?? \'\')', $field),
        ];
        if (array_map(fn (Node $write): string => $this->spelling($write), $writes) !== $required) {
            return;
        }
        foreach ($variables[$field] ?? [] as $offset) {
            if ($this->references[$offset]['byte_offset'] > end($writes)->getEndFilePos()) {
                $this->registryDispatch[$offset] = [
                    'producer' => 'Gallery\\Services\\maintenance_center_task_registry',
                    'field' => $field,
                ];
            }
        }
    }

    /** Read literal analyzer and executor fields from the authoritative registry.
     * @param Node\Stmt\Function_ $function Registry declaration.
     * @param string $namespace Registry namespace.
     * @return void
     */
    private function readMaintenanceRegistry(Node\Stmt\Function_ $function, string $namespace): void
    {
        $return = count($function->stmts) === 1 ? $function->stmts[0] : null;
        if (!$return instanceof Node\Stmt\Return_ || !$return->expr instanceof Node\Expr\Array_) {
            return;
        }
        $name = $function->namespacedName->toString();
        foreach ($return->expr->items as $task) {
            if (!$task?->value instanceof Node\Expr\Array_) {
                continue;
            }
            foreach ($task->value->items as $field) {
                if (!$field?->key instanceof Node\Scalar\String_
                    || !in_array($field->key->value, ['analyzer', 'executor'], true)) {
                    continue;
                }
                $value = $field->value;
                if ($value instanceof Node\Expr\BinaryOp\Concat
                    && $value->left instanceof Node\Scalar\MagicConst\Namespace_
                    && $value->right instanceof Node\Scalar\String_) {
                    $this->registryValues[$name][$field->key->value][] = [
                        'names' => [$namespace . $value->right->value], 'space' => 'function', 'line' => $field->getStartLine(),
                    ];
                } elseif ($value instanceof Node\Scalar\String_) {
                    $this->registryValues[$name][$field->key->value][] = [
                        'names' => [ltrim($value->value, '\\')], 'space' => 'function', 'line' => $field->getStartLine(),
                    ];
                }
            }
        }
    }

    /** Resolve syntax with a fixed lexical receiver.
     * @param Node $node Receiver.
     * @param string|null $type Lexical type.
     * @param string|null $parent Lexical parent.
     * @param array<string,string> $parameters Native receiver hints by variable.
     * @return string|null Resolved class name or unknown.
     */
    private function receiver(Node $node, ?string $type, ?string $parent, array $parameters): ?string
    {
        if ($node instanceof Node\Name) {
            return match (strtolower($node->toString())) {
                'self' => $type, 'parent' => $parent, 'static' => null,
                default => $node->toString(),
            };
        }
        if ($node instanceof Node\Expr\Variable && is_string($node->name)) {
            return $node->name === 'this' ? $type : ($parameters[$node->name] ?? null);
        }
        if ($node instanceof Node\Expr\New_) {
            return $this->receiver($node->class, $type, $parent, $parameters);
        }
        return null;
    }

    /** Read a native named object type in the declaration's lexical scope.
     * @param Node|null $hint Native type syntax.
     * @param string|null $type Declaring class.
     * @param string|null $parent Declaring class's parent.
     * @return array{class:string,nullable:bool}|null Named object type or unproved type.
     */
    private function nativeObjectType(?Node $hint, ?string $type = null, ?string $parent = null): ?array
    {
        $nullable = $hint instanceof Node\NullableType;
        $class = $nullable ? $hint->type : $hint;
        if ($hint instanceof Node\UnionType && count($hint->types) === 2) {
            [$first, $second] = $hint->types;
            if ($first instanceof Node\Identifier && strtolower($first->name) === 'null') {
                $class = $second;
                $nullable = true;
            } elseif ($second instanceof Node\Identifier && strtolower($second->name) === 'null') {
                $class = $first;
                $nullable = true;
            }
        }
        if (!$class instanceof Node\Name) {
            return null;
        }
        $resolved = $this->receiver($class, $type, $parent, []);
        return $resolved === null ? null : ['class' => $resolved, 'nullable' => $nullable];
    }

    /** Index declared and promoted properties, including declarations that block inference.
     * @param Node\Stmt\Class_ $class Declaring class syntax.
     * @param string $owner Class occurrence.
     * @param string $type Lexical class name.
     * @param string|null $parent Lexical parent name.
     * @return void
     */
    private function indexProperties(Node\Stmt\Class_ $class, string $owner, string $type, ?string $parent): void
    {
        foreach ($class->getProperties() as $declaration) {
            $hint = $declaration->isStatic() || $declaration->hooks
                ? null : $this->nativeObjectType($declaration->type, $type, $parent);
            foreach ($declaration->props as $property) {
                $this->properties[$owner][$property->name->name][] = [
                    'type' => $hint, 'private' => $declaration->isPrivate(), 'line' => $property->getStartLine(),
                ];
            }
        }
        foreach ($class->getMethods() as $method) {
            if (strtolower($method->name->name) !== '__construct') {
                continue;
            }
            foreach ($method->params as $parameter) {
                if (!$parameter->isPromoted() || !is_string($parameter->var->name)) {
                    continue;
                }
                $this->properties[$owner][$parameter->var->name][] = [
                    'type' => $parameter->hooks ? null : $this->nativeObjectType($parameter->type, $type, $parent),
                    'private' => (bool) ($parameter->flags & \PhpParser\Modifiers::PRIVATE),
                    'line' => $parameter->getStartLine(),
                ];
            }
        }
    }

    /** Return function names in PHP namespace fallback order.
     * @param Node\Expr\FuncCall $call Function call syntax.
     * @return list<string> Candidate names, or an empty list for dynamic syntax.
     */
    private function functionNames(Node\Expr\FuncCall $call): array
    {
        if (!$call->name instanceof Node\Name) {
            return [];
        }
        $qualified = $call->name->getAttribute('namespacedName');
        return $qualified instanceof Node\Name
            ? [$qualified->toString(), $call->name->toString()]
            : [$call->name->toString()];
    }

    /** Extract one tree with lexical namespace, owning declaration and receiver evidence.
     * @param list<Node> $nodes Parsed statements.
     * @return void
     */
    public function analyze(array $nodes): void
    {
        $owner = $this->declareSymbol('file', $this->path, '', null, null, false);
        foreach ($nodes as $node) {
            $this->walk($node, $owner, '', null, null, [], false);
        }
        $this->analyzeDynamicCalls();
    }

    /** Walk a node and its children while tracking declaration ownership.
     * @param Node $node AST node.
     * @param string $owner Origin occurrence.
     * @param string $namespace Lexical namespace.
     * @param string|null $type Owning type.
     * @param string|null $parent Lexical parent.
     * @param array<string,string> $parameters Statically typed receiver hints.
     * @param bool $conditional Conditional declaration position.
     * @return void
     */
    private function walk(Node $node, string $owner, string $namespace, ?string $type, ?string $parent, array $parameters, bool $conditional): void
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $namespace = $node->name?->toString() ?? '';
        } elseif ($node instanceof Node\Stmt\ClassLike) {
            $type = $node->namespacedName?->toString() ?? ($this->path . '#anonymous:' . $node->getStartFilePos());
            $parent = $node instanceof Node\Stmt\Class_ ? $node->extends?->toString() : null;
            $kind = strtolower(substr($node->getType(), strlen('Stmt_')));
            $owner = $this->declareSymbol(rtrim($kind, '_'), $type, $namespace, null, $node, $conditional);
            if ($node instanceof Node\Stmt\Class_) {
                $this->indexProperties($node, $owner, $type, $parent);
            }
            foreach (['extends', 'implements'] as $relation) {
                $targets = $node->$relation ?? [];
                foreach (is_array($targets) ? $targets : [$targets] as $target) {
                    $this->symbols[$owner]['relationships'][$relation][] = $target->toString();
                    $this->reference($owner, $target, 'type_reference', [$target->toString()], 'type');
                }
            }
        } elseif ($node instanceof Node\Stmt\TraitUse) {
            foreach ($node->traits as $target) {
                $this->symbols[$owner]['relationships']['traits'][] = $target->toString();
                $this->reference($owner, $target, 'type_reference', [$target->toString()], 'type');
            }
        } elseif ($node instanceof Node\FunctionLike) {
            if ($node instanceof Node\Stmt\ClassMethod) {
                $name = $type . '::' . $node->name->name;
                $kind = strtolower($node->name->name) === '__construct' ? 'constructor' : 'method';
            } elseif ($node instanceof Node\Stmt\Function_) {
                $name = $node->namespacedName->toString();
                $kind = 'function';
            } else {
                $name = $this->path . '#closure:' . $node->getStartFilePos();
                $kind = 'closure';
            }
            $owner = $this->declareSymbol($kind, $name, $namespace, $kind === 'function' ? null : $type, $node, $conditional);
            $this->functionNodes[$owner] = $node;
            if ($node instanceof Node\Stmt\Function_) {
                $return = $this->nativeObjectType($node->getReturnType());
                if ($return !== null) {
                    $this->functionReturns[$owner] = $return;
                }
            }
            if ($node instanceof Node\Stmt\Function_ && $name === 'Gallery\\Services\\maintenance_center_task_registry'
                && $this->path === 'app/services/maintenance_center/registry.php') {
                $this->readMaintenanceRegistry($node, $namespace);
            }
            $parameters = [];
            foreach ($node->getParams() as $parameter) {
                $hint = $parameter->type instanceof Node\NullableType ? $parameter->type->type : $parameter->type;
                if ($hint instanceof Node\Name && is_string($parameter->var->name)) {
                    $resolved = $this->receiver($hint, $type, $parent, []);
                    if ($resolved !== null) {
                        $parameters[$parameter->var->name] = $resolved;
                    }
                }
            }
            $conditional = true;
        } elseif ($node instanceof Node\Stmt\Const_ || $node instanceof Node\Stmt\ClassConst) {
            foreach ($node->consts as $constant) {
                $name = $type !== null ? $type . '::' . $constant->name->name : $constant->namespacedName->toString();
                $constantId = $this->declareSymbol('constant', $name, $namespace, $type, $node, $conditional);
                $this->symbols[$constantId]['value_expression'] = $this->spelling($constant->value);
            }
        } elseif ($node instanceof Node\Stmt\EnumCase) {
            $constantId = $this->declareSymbol('constant', $type . '::' . $node->name->name, $namespace, $type, $node, $conditional);
            $this->symbols[$constantId]['value_expression'] = $node->expr === null ? null : $this->spelling($node->expr);
        } elseif ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name
            && strtolower($node->name->toString()) === 'define'
            && ($node->args[0] ?? null) instanceof Node\Arg && $node->args[0]->value instanceof Node\Scalar\String_
            && ($node->args[1] ?? null) instanceof Node\Arg) {
            $name = $node->args[0]->value->value;
            $separator = strrpos($name, '\\');
            $constantId = $this->declareSymbol(
                'constant', $name, $separator === false ? '' : substr($name, 0, $separator), null, $node, $conditional
            );
            $this->symbols[$constantId]['value_expression'] = $this->spelling($node->args[1]->value);
            $this->symbols[$constantId]['origin'] = 'literal_define';

        }

        if ($node instanceof Node\Expr\Assign && isset($this->functionNodes[$owner])) {
            $this->assignments[$owner][] = $node;
        }
        $this->inspectReference($node, $owner, $type, $parent, $parameters);
        foreach ($node->getSubNodeNames() as $property) {
            $children = $node->$property;
            foreach (is_array($children) ? $children : [$children] as $child) {
                if ($child instanceof Node) {
                    $this->walk($child, $owner, $namespace, $type, $parent, $parameters, $conditional
                        || $node instanceof Node\Stmt\If_ || $node instanceof Node\Stmt\Switch_
                        || $node instanceof Node\Stmt\TryCatch || $node instanceof Node\Stmt\For_
                        || $node instanceof Node\Stmt\Foreach_ || $node instanceof Node\Stmt\While_
                        || $node instanceof Node\Stmt\Do_);
                }
            }
        }
    }

    /** Extract reference evidence from recognized expression and type nodes.
     * @param Node $node Syntax node.
     * @param string $owner Origin occurrence.
     * @param string|null $type Owning type.
     * @param string|null $parent Lexical parent.
     * @param array<string,string> $parameters Native receiver hints.
     * @return void
     */
    private function inspectReference(Node $node, string $owner, ?string $type, ?string $parent, array $parameters): void
    {
        if ($node instanceof Node\Expr\ConstFetch && !in_array(strtolower($node->name->toString()), ['null', 'true', 'false'], true)) {
            $names = [$node->name->toString()];
            $qualified = $node->name->getAttribute('namespacedName');
            if ($qualified instanceof Node\Name) {
                array_unshift($names, $qualified->toString());
            }
            $this->reference($owner, $node, 'constant_reference', $names, 'constant');
        }
        if ($node instanceof Node\Expr\ClassConstFetch && $node->name instanceof Node\Identifier
            && strtolower($node->name->name) !== 'class') {
            $class = $this->receiver($node->class, $type, $parent, $parameters);
            $this->reference($owner, $node, 'constant_reference', $class === null ? [] : [$class . '::' . $node->name->name],
                'constant', $class === null ? 'dynamic_constant_owner' : null);
        }
        if ($node instanceof Node\Expr\FuncCall) {
            $names = $this->functionNames($node);
            $kind = $node->isFirstClassCallable() ? 'callable_reference' : 'executable_call';
            $offset = count($this->references);
            $this->reference($owner, $node, $kind, $names, 'function', $names ? null : 'variable_function');
            if (!$node->isFirstClassCallable() && $node->name instanceof Node\Expr\Variable
                && is_string($node->name->name)) {
                $this->variableCalls[$owner][$node->name->name][] = $offset;
            }
            if (!$node->isFirstClassCallable() && $names) {
                $arguments = [];
                foreach ($node->args as $position => $argument) {
                    if (!$argument instanceof Node\Arg || $argument->unpack || $argument->name !== null) {
                        $arguments = [];
                        break;
                    }
                    $target = $this->callableTarget($argument->value, $type, $parent);
                    if ($target !== null) {
                        $arguments[$position] = $target;
                    }
                }
                if ($arguments) {
                    $this->callableArguments[$offset] = $arguments;
                }
            }
            if (!$node->isFirstClassCallable() && $names) {
                $callback = match (strtolower(end($names))) {
                    'array_map', 'call_user_func', 'call_user_func_array', 'register_shutdown_function',
                    'set_error_handler', 'set_exception_handler', 'spl_autoload_register' => 0,
                    'array_filter', 'array_walk', 'array_walk_recursive', 'iterator_apply', 'array_reduce', 'usort', 'uasort', 'uksort', 'preg_replace_callback' => 1,
                    default => null,
                };
                if ($callback !== null && isset($node->args[$callback])) {
                    $argument = $node->args[$callback];
                    if ($argument instanceof Node\Arg && !$argument->unpack && ($argument->name === null || $argument->name->name === 'callback')) {
                        $this->callable($owner, $argument->value, $type, $parent);
                    } else {
                        $this->reference($owner, $node, 'callable_registration', [], 'function', 'unknown_callback_arguments');
                    }
                }
                if (strtolower(end($names)) === 'preg_replace_callback_array' && isset($node->args[0])) {
                    $map = $node->args[0]->value;
                    if ($map instanceof Node\Expr\Array_) {
                        foreach ($map->items as $item) {
                            if ($item !== null) {
                                $this->callable($owner, $item->value, $type, $parent);
                            }
                        }
                    } else {
                        $this->reference($owner, $node, 'callable_registration', [], 'function', 'runtime_callback_map');
                    }
                }
                if (in_array(strtolower(end($names)), ['function_exists', 'is_callable'], true) && isset($node->args[0])
                    && $node->args[0]->value instanceof Node\Scalar\String_) {
                    $this->reference($owner, $node, 'callable_reference',
                        [ltrim($node->args[0]->value->value, '\\')], 'function');
                }
            }
        } elseif ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall
            || $node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\New_) {
            $construct = $node instanceof Node\Expr\New_;
            $receiver = $node->class ?? $node->var;
            $class = $this->receiver($receiver, $type, $parent, $parameters);
            $method = $construct ? '__construct' : ($node->name instanceof Node\Identifier ? $node->name->name : null);
            $reason = $class === null ? 'unknown_or_dynamic_receiver' : ($method === null ? 'dynamic_method' : null);
            $kind = !$construct && $node->isFirstClassCallable() ? 'callable_reference' : 'executable_call';
            if (($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall)
                && $method !== null && $receiver instanceof Node\Expr\FuncCall && !$receiver->isFirstClassCallable()
                && ($names = $this->functionNames($receiver))) {
                $this->factoryReceivers[count($this->references)] = [
                    'names' => $names, 'method' => $method, 'nullsafe' => $node instanceof Node\Expr\NullsafeMethodCall,
                    'scope' => $type,
                ];
            }
            if (($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall)
                && $method !== null && $receiver instanceof Node\Expr\PropertyFetch
                && $receiver->var instanceof Node\Expr\Variable && $receiver->var->name === 'this'
                && $receiver->name instanceof Node\Identifier && $type !== null
                && ($this->functionNodes[$owner] ?? null) instanceof Node\Stmt\ClassMethod
                && !$this->functionNodes[$owner]->isStatic()) {
                $this->propertyReceivers[count($this->references)] = [
                    'property' => $receiver->name->name, 'method' => $method,
                    'nullsafe' => $node instanceof Node\Expr\NullsafeMethodCall, 'scope' => $type,
                ];
            }
            $this->reference($owner, $node, $kind, $reason === null ? [$class . '::' . $method] : [], 'method', $reason);
            if ($construct && $class !== null) {
                $this->reference($owner, $node, 'type_reference', [$class], 'type');
            }
            if ($construct && $class !== null && str_starts_with(strtolower($class), 'reflection')) {
                $this->reference($owner, $node, 'executable_call', [], 'method', 'reflection');
            }
        } elseif ($node instanceof Node\Expr\Include_) {
            $path = $node->expr instanceof Node\Scalar\String_ ? null : $this->includePath($node->expr);
            $this->reference($owner, $node, 'include', $path === null ? [] : [$path], 'file', $path === null ? 'dynamic_include' : null);
        } elseif ($node instanceof Node\Param || $node instanceof Node\FunctionLike || $node instanceof Node\Stmt\Property
            || $node instanceof Node\Stmt\Catch_ || $node instanceof Node\Expr\Instanceof_
            || $node instanceof Node\Expr\ClassConstFetch) {
            $hint = match (true) {
                $node instanceof Node\FunctionLike => $node->getReturnType(),
                $node instanceof Node\Stmt\Catch_ => $node->types,
                $node instanceof Node\Expr\Instanceof_, $node instanceof Node\Expr\ClassConstFetch => $node->class,
                default => $node->type,
            };
            $types = $hint instanceof Node\ComplexType ? ($hint->types ?? [$hint->type]) : (is_array($hint) ? $hint : [$hint]);
            foreach ($types as $candidate) {
                if ($candidate instanceof Node\Name) {
                    $resolved = $this->receiver($candidate, $type, $parent, []);
                    $this->reference($owner, $candidate, 'type_reference', $resolved === null ? [] : [$resolved],
                        'type', $resolved === null ? 'late_static_binding' : null);
                }
            }
        }
        $doc = $node->getDocComment();
        if ($doc !== null && isset($this->symbols[$owner]) && $this->symbols[$owner]['phpdoc'] === $doc->getText()) {
            preg_match_all('/@(?:throws|see|uses)\s+([^\s*]+)/', $doc->getText(), $matches);
            foreach ($matches[1] as $name) {
                $qualified = str_starts_with($name, '\\');
                $spelling = rtrim(ltrim($name, '\\'), '()');
                $space = str_contains($spelling, '::') ? 'method' : (str_ends_with($name, '()') ? 'function' : 'type');
                $this->reference($owner, $node, 'documentation_reference', [$spelling], $space,
                    $qualified ? null : 'unqualified_phpdoc_name');
            }
        }
    }

    /** Resolve common source-relative include expressions without evaluating PHP.
     * @param Node\Expr $node Include expression.
     * @return string|null Relative target or unknown.
     */
    private function includePath(Node\Expr $node): ?string
    {
        if ($node instanceof Node\Scalar\MagicConst\Dir) {
            return dirname($this->path);
        }
        if ($node instanceof Node\Scalar\MagicConst\File) {
            return $this->path;
        }
        if ($node instanceof Node\Scalar\String_) {
            return $node->value;
        }
        if ($node instanceof Node\Expr\BinaryOp\Concat) {
            $left = $this->includePath($node->left);
            $right = $this->includePath($node->right);
            return $left !== null && $right !== null ? $left . $right : null;
        }
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name
            && $node->name->toString() === 'dirname' && ($node->args[0] ?? null) instanceof Node\Arg) {
            $levels = $node->args[1]->value ?? null;
            if ($levels !== null && (!$levels instanceof Node\Scalar\Int_ || $levels->value < 1)) {
                return null;
            }
            $path = $this->includePath($node->args[0]->value);
            return $path === null ? null : dirname($path, $levels?->value ?? 1);
        }
        return null;
    }
}
