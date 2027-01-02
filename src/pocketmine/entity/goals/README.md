# MCPE 0.14.3 goal-based mob AI

This folder is the PHP port of the mob AI system of Minecraft Pocket
Edition 0.14.3 (`libminecraftpe.so`, Ghidra reconstruction), rebuilt on
top of the PocketMine entity engine.

## Files

| File | Ported from (libminecraftpe.so) |
|------|-------------------------------|
| `Goal.php` | `Goal` base class (vtable 0x70a398) |
| `GoalSelector.php` | `GoalSelector` + `InternalGoal` |
| `LookControl.php` | `LookControl` (Mob+0xc48) |
| `MoveControl.php` | `MoveControl` (Mob+0xc4c) |
| `JumpControl.php` | `JumpControl` (Mob+0xc50) |
| `BodyControl.php` | `BodyControl` (Mob+0xc54) |
| `PathNavigation.php` | `PathNavigation` (Mob+0xc58, follow range 16) |
| `Sensing.php` | `Sensing` (Mob+0xc5c) |
| `RandomPos.php` | `RandomPos` generator |
| `TargetGoal.php` | targeting goal base |
| `<Mob>Goal.php` | the individual goals (priorities and constructor arguments exactly match the decompiled mob constructors) |

Every file header lists the reconstructed addresses it was ported
from.

## Tick pipeline

`Creature::serverAiStep()` (the port of `Mob::newServerAiStep`,
addr 0x004d5324) runs, in order:

1. `checkDespawn()` - MCPE despawn rules + no-action timer
2. clear the `Sensing` caches
3. `targetGoalSelector->tick()` - target selection
4. `goalSelector->tick()` - the goal selection algorithm
   (priority + control-flag co-existence + `canBeReplacedBy`)
5. `navigation->tick()` - move control target = current path node
6. `aiStep()` - convert AI state into motion
7. `moveControl->tick()`, `lookControl->tick()`, `jumpControl->tick()`, `bodyControl->tick()`

Mob classes register their goal sets by overriding
`Creature::registerGoals(GoalSelector $goals, GoalSelector $targets)`
with the same goals and priorities as the decompiled constructors
(see e.g. `Zombie::registerGoals`).

## Configuration (genisys.yml)

```yaml
mobs:
 # MCPE 0.14.3 goal-based mob AI (this folder)
 ai: true
 # MCPE 0.14.3 natural mob spawning (entity/MobFactory.php:
 # night monster rings around players + animal herds on new chunks)
 natural-spawning: true
```

Both default to `true`; setting them to `false` restores the old
standing-still mobs / no natural spawning.

## Deviations from the binary

- `PathNavigation` computes paths with a bounded greedy walk plus a
  200-node A* fallback instead of the native A* pathfinder - running
  the full pathfinder per mob in PHP is too expensive.
- The natural spawner's per-block monster data lookup (unresolved
  block virtual in the reconstruction) is replaced by the biome
  monster lists (the default 0.14.3 monster set ported from
  `Biome::initBiomes`).
- Population caps use the Java-1.8-style per-category caps
  (Animal 10 / Monster 70 / Water 5 / Ambient 15) with the decompiled
  `liveCount < rand(cap)` throttle.
