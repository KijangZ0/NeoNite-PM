<?php

/*
 * PathNavigation - PHP port of the MCPE 0.14.3 PathNavigation.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   PathNavigation::moveTo(Vec3 const&, float)              addr 0x004a56c4
 *   PathNavigation::moveTo(unique_ptr<Path>, float)         addr 0x004d6fd0
 *   PathNavigation::stop()                                  addr 0x004a4f1c
 *   PathNavigation::tick()                                  addr 0x004d7750
 *   PathNavigation::_canUpdatePath() const                  addr 0x004a5f6c
 *   PathNavigation::_getTempMobPos() const                  addr 0x004a5c40
 *   PathNavigation::PathNavigation(Mob&, Level*, float)     addr 0x004d6ec8
 *   PathNavigation::setAvoidSun/setCanFloat/setAvoidWater/
 *   setCanOpenDoors/setCanPassDoors                          0x004a4bd8-0x004a4c64
 *   Path::isDone()/next()/currentPos()                       0x00611748...
 *
 * Deviation from the binary: the original drives an exact A* path
 * (PathFinder addr 0x006b29c8) over walk nodes. Running full A* for
 * every mob in PHP is too expensive, so this port keeps the exact
 * public API and tick behaviour (move control target = current path
 * node, isDone() when the index runs past the node list, recompute
 * every _REPATH_INTERVAL ticks like _updatePath) but computes the
 * node list with a bounded greedy line-walk with 8-way detours,
 * using the engine's Creature::ifjump() walkability rules, plus a
 * small bounded A* fallback when the direct line is blocked.
 *
 * Navigation flags stored at this+0x10 (avoidSun), this+0x14
 * (repath interval), this+0x1c..0x24 (last path start), and the
 * ctor's follow range (16.0 blocks, Mob::_ctor addr 0x004ec044).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class PathNavigation{

        /** how often a path is recomputed while following (ticks) */
        const REPATH_INTERVAL = 20;
        /** maximum nodes explored by the fallback A* */
        const MAX_ASTAR_NODES = 200;

        /** @var Creature */
        private $mob;
        /** @var float */
        private $followRange;
        /** @var float */
        private $speed = 1.0;
        /** @var Vector3[] */
        private $path = [];
        /** @var int */
        private $index = 0;
        /** @var int */
        private $ticksSinceRepath = 0;
        /** @var int */
        private $stuckCheckTicks = 40;
        /** @var int */
        private $stuckEscapes = 2;
        /** @var float */
        private $stuckX = 0.0;
        /** @var float */
        private $stuckZ = 0.0;
        /** @var float */
        private $stuckY = 0.0;
        /** @var bool */
        private $avoidSun = false;
        /** @var bool */
        private $canFloat = false;
        /** @var bool */
        private $avoidWater = false;
        /** @var bool */
        private $canOpenDoors = false;
        /** @var bool */
        private $canPassDoors = true;
        /** @var float|null target the navigation is heading for */
        private $targetX = null;
        private $targetY = null;
        private $targetZ = null;

        public function __construct(Creature $mob, $followRange = 16.0){
                $this->mob = $mob;
                $this->followRange = $followRange;
        }

        /**
         * @param float $x
         * @param float $y
         * @param float $z
         * @param float $speed
         *
         * @return bool true when a path was found
         */
        public function moveTo($x, $y, $z, $speed = 1.0){
                if(!$this->mob->getLevel()->isChunkLoaded(((int) floor($x)) >> 4, ((int) floor($z)) >> 4)){
                        return false; // never path into unloaded terrain
                }
                $path = $this->findPath($x, $y, $z);
                if($path === null){
                        /*
                         * WallClimberPathNavigation (0.14.3 spiders): a
                         * climber without a walkable path drives straight
                         * at the target - the climbing physics carries it
                         * over the wall. A single direct node keeps the
                         * move control pressing forward into the obstacle.
                         */
                        if(!$this->mob->canWallClimb()){
                                return false;
                        }
                        $path = [new Vector3($x, $y, $z)];
                }
                $this->path = $path;
                $this->index = 0;
                $this->speed = $speed;
                $this->targetX = $x;
                $this->targetY = $y;
                $this->targetZ = $z;
                // random phase: a horde that starts chasing in the same tick
                // would otherwise all recompute their paths on the same ticks
                // and burst the main thread
                $this->ticksSinceRepath = -mt_rand(0, self::REPATH_INTERVAL);
                return true;
        }

        public function stop(){
                $this->path = [];
                $this->index = 0;
                $this->targetX = null;
                $this->targetY = null;
                $this->targetZ = null;
        }

        /**
         * @return bool
         */
        public function isDone(){
                return $this->index >= count($this->path);
        }

        /**
         * @return Vector3[]
         */
        public function getPath(){
                return $this->path;
        }

        /**
         * @return float
         */
        public function getSpeed(){
                return $this->speed;
        }

        /**
         * @param float $speed
         */
        public function setSpeed($speed){
                $this->speed = $speed;
        }

        /**
         * @param bool $value
         */
        public function setAvoidSun($value){
                $this->avoidSun = $value;
        }

        /**
         * @param bool $value
         */
        public function setCanFloat($value){
                $this->canFloat = $value;
        }

        /**
         * @param bool $value
         */
        public function setAvoidWater($value){
                $this->avoidWater = $value;
        }

        /**
         * @param bool $value
         */
        public function setCanOpenDoors($value){
                $this->canOpenDoors = $value;
        }

        /**
         * @param bool $value
         */
        public function setCanPassDoors($value){
                $this->canPassDoors = $value;
        }

        /**
         * @return bool
         */
        public function canOpenDoors(){
                return $this->canOpenDoors;
        }

        /**
         * @return bool
         */
        public function canPassDoors(){
                return $this->canPassDoors;
        }

        /**
         * @return bool
         */
        public function getAvoidWater(){
                return $this->avoidWater;
        }

        /**
         * PathNavigation::tick() - keeps the mob's MoveControl aimed at
         * the current path node (or the mob's own position when idle).
         */
        public function tick(){
                $mob = $this->mob;
                $this->ticksSinceRepath++;

                if($this->isDone()){
                        // refresh the path towards a live target (PathNavigation::_updatePath)
                        if($this->targetX !== null and $this->ticksSinceRepath >= self::REPATH_INTERVAL){
                                $this->ticksSinceRepath = 0;
                                $this->moveTo($this->targetX, $this->targetY, $this->targetZ, $this->speed);
                        }
                        return;
                }

                $node = $this->path[$this->index];

                /*
                 * No-progress escape: if the mob has barely moved while the
                 * index stayed put, the node is physically unreachable
                 * (path overestimated a gap or a climb). Force one recompute,
                 * and if that does not help, give the path up so the goals
                 * pick a new one instead of grinding against a wall.
                 * Vertical progress counts as movement too - a spider
                 * climbing a wall barely moves horizontally on purpose.
                 */
                if(--$this->stuckCheckTicks <= 0){
                        $this->stuckCheckTicks = 40;
                        $movedSq = ($mob->x - $this->stuckX) ** 2 + ($mob->z - $this->stuckZ) ** 2 + ($mob->y - $this->stuckY) ** 2;
                        $this->stuckX = $mob->x;
                        $this->stuckZ = $mob->z;
                        $this->stuckY = $mob->y;
                        if($movedSq < 0.16){
                                if($this->stuckEscapes > 0){
                                        $this->stuckEscapes--;
                                        $this->targetX = $node->x;
                                        $this->targetY = $node->y;
                                        $this->targetZ = $node->z;
                                        $this->moveTo($node->x, $node->y, $node->z, $this->speed);
                                }else{
                                        $this->stop();
                                        return;
                                }
                        }else{
                                $this->stuckEscapes = 2;
                        }
                }

                // advance when the node is reached (horizontal 0.7, vertical 1.5)
                $dx = $mob->x - $node->x;
                $dy = $mob->y - $node->y;
                $dz = $mob->z - $node->z;
                if($dx * $dx + $dz * $dz < 0.49 and abs($dy) < 1.5){
                        $this->index++; // Path::next()
                        if($this->isDone()){
                                return;
                        }
                        $node = $this->path[$this->index];
                }

                // periodic recompute towards moving targets
                if($this->ticksSinceRepath >= self::REPATH_INTERVAL and $this->targetX !== null){
                        $this->ticksSinceRepath = 0;
                        $distSq = ($this->targetX - $mob->x) ** 2 + ($this->targetZ - $mob->z) ** 2;
                        if($distSq > 2.25){
                                $this->moveTo($this->targetX, $this->targetY, $this->targetZ, $this->speed);
                                if($this->isDone()){
                                        return;
                                }
                                $node = $this->path[$this->index];
                        }
                }

                // PathNavigation::tick tail: moveControl->setWantedPosition(currentPos, speed)
                $mob->getMoveControl()->setWantedPosition($node->x, $node->y, $node->z, $this->speed);
        }

        /**
         * Walkability check using the engine's Y-axis rule
         * (Creature::ifjump): returns the y a mob would stand at when
         * moving into column (x,z) at height y, or null when blocked.
         *
         * @param int $x
         * @param int $y
         * @param int $z
         *
         * @return int|null
         */
        private function standableY($x, $y, $z){
                $mob = $this->mob;
                $level = $mob->getLevel();

                /*
                 * Unloaded chunks read as all air (and getBlockIdAt would
                 * materialize empty ones on demand) - treat them as walls
                 * so paths never lead mobs off the loaded world.
                 */
                if(!$level->isChunkLoaded(((int) floor($x)) >> 4, ((int) floor($z)) >> 4)){
                        return null;
                }

                $feet = $mob->whatBlock($level, new Vector3($x, $y, $z));
                if($feet === "air"){
                        /*
                         * Headroom: the standable check used to look at the
                         * feet cell only, so 1.9-block tall mobs received
                         * paths through one-high gaps and jammed against
                         * them forever. Anything taller than a 1-block gap
                         * needs the cell above the feet open too.
                         */
                        if($mob->height > 1.0 and $mob->whatBlock($level, new Vector3($x, $y + 1, $z)) === "block"){
                                return null;
                        }
                        $below = $mob->whatBlock($level, new Vector3($x, $y - 1, $z));
                        if($below === "block" or $below === "half"){
                                return $y;
                        }
                        if($below === "air"){
                                // allow stepping down up to 3 blocks
                                for($i = 1; $i <= 3; $i++){
                                        $b = $mob->whatBlock($level, new Vector3($x, $y - 1 - $i, $z));
                                        if($b === "block" or $b === "half"){
                                                return $y - $i;
                                        }
                                        if($b === "lava"){
                                                return null;
                                        }
                                }
                                return null;
                        }
                        if($below === "water"){
                                return $this->canFloat ? $y : null;
                        }
                        return null; // lava and unjumpable
                }
                if($feet === "water"){
                        return $this->canFloat ? $y : null;
                }
                if($feet === "climb"){
                        return $y;
                }
                if($feet === "half"){
                        return $y;
                }
                return null; // block / high / lava
        }

        /**
         * Bounded greedy walk + A* fallback.
         *
         * @param float $x
         * @param float $y
         * @param float $z
         *
         * @return Vector3[]|null
         */
        private function findPath($x, $y, $z){
                $mob = $this->mob;
                $startX = (int) floor($mob->x);
                $startY = (int) round($mob->y);
                $startZ = (int) floor($mob->z);
                $endX = (int) floor($x);
                $endY = (int) round($y);
                $endZ = (int) floor($z);

                $rangeSq = $this->followRange * $this->followRange;
                if(($endX - $mob->x) ** 2 + ($endZ - $mob->z) ** 2 > $rangeSq){
                        // clamp the goal to the follow range circle
                        $dist = sqrt(($endX - $mob->x) ** 2 + ($endZ - $mob->z) ** 2);
                        $endX = (int) floor($mob->x + ($endX - $mob->x) / $dist * $this->followRange);
                        $endZ = (int) floor($mob->z + ($endZ - $mob->z) / $dist * $this->followRange);
                }

                if($this->standableY($endX, $endY, $endZ) === null){
                        // goal not walkable - find the closest standable column nearby
                        $found = null;
                        for($r = 1; $r <= 2 and $found === null; $r++){
                                for($ox = -$r; $ox <= $r and $found === null; $ox++){
                                        for($oz = -$r; $oz <= $r; $oz++){
                                                for($oy = -1; $oy <= 2; $oy++){
                                                        if($this->standableY($endX + $ox, $endY + $oy, $endZ + $oz) !== null){
                                                                $found = [$endX + $ox, $endY + $oy, $endZ + $oz];
                                                                break;
                                                        }
                                                }
                                        }
                                }
                        }
                        if($found === null){
                                return null;
                        }
                        $endX = $found[0];
                        $endY = $found[1];
                        $endZ = $found[2];
                }

                $startY = $this->standableY($startX, $startY, $startZ);
                if($startY === null){
                        $startY = (int) round($mob->y);
                }

                // greedy line walk first (fast path)
                $path = $this->greedyWalk($startX, $startY, $startZ, $endX, $endY, $endZ);
                if($path !== null){
                        return $path;
                }

                // A* fallback for blocked lines
                return $this->astarWalk($startX, $startY, $startZ, $endX, $endY, $endZ);
        }

        /**
         * @param int $sx
         * @param int $sy
         * @param int $sz
         * @param int $ex
         * @param int $ey
         * @param int $ez
         *
         * @return Vector3[]|null
         */
        private function greedyWalk($sx, $sy, $sz, $ex, $ey, $ez){
                $path = [];
                $x = $sx;
                $y = $sy;
                $z = $sz;
                $steps = (abs($ex - $sx) + abs($ez - $sz)) * 2 + 2;

                for($i = 0; $i < $steps; $i++){
                        if($x === $ex and $z === $ez){
                                return $path;
                        }
                        $dx = $ex > $x ? 1 : ($ex < $x ? -1 : 0);
                        $dz = $ez > $z ? 1 : ($ez < $z ? -1 : 0);

                        $moved = false;
                        // try diagonal then each cardinal direction
                        // (parentheses required: "and" binds looser than ?:)
                        $tries = ($dx !== 0 and $dz !== 0)
                                ? [[$dx, 0], [0, $dz], [$dx, $dz]]
                                : [[$dx, $dz], [$dx === 0 ? 1 : 0, $dz === 0 ? 1 : 0], [$dx === 0 ? -1 : 0, $dz === 0 ? -1 : 0]];

                        foreach($tries as $t){
                                if($t[0] === 0 and $t[1] === 0){
                                        continue;
                                }
                                for($dy = 1; $dy >= -3; $dy--){
                                        $ny = $this->standableY($x + $t[0], $y + $dy, $z + $t[1]);
                                        if($ny !== null and abs($ny - $y) <= 1){
                                                $x += $t[0];
                                                $z += $t[1];
                                                $y = $ny;
                                                $path[] = new Vector3($x + 0.5, $y, $z + 0.5);
                                                $moved = true;
                                                break 2;
                                        }
                                }
                        }
                        if(!$moved){
                                return null;
                        }
                }
                return null;
        }

        /**
         * @param int $sx
         * @param int $sy
         * @param int $sz
         * @param int $ex
         * @param int $ey
         * @param int $ez
         *
         * @return Vector3[]|null
         */
        private function astarWalk($sx, $sy, $sz, $ex, $ey, $ez){
                $open = [];
                $cameFrom = [];
                $gScore = [];

                $startKey = "$sx,$sy,$sz";
                $gScore[$startKey] = 0.0;
                $open[] = [$startKey, $sx, $sy, $sz, 0.0]; // key,x,y,z,f
                $expanded = 0;
                $closed = [];

                while(!empty($open)){
                        // pick lowest f
                        $bestI = 0;
                        for($i = 1; $i < count($open); $i++){
                                if($open[$i][4] < $open[$bestI][4]){
                                        $bestI = $i;
                                }
                        }
                        $current = $open[$bestI];
                        unset($open[$bestI]);
                        $open = array_values($open);

                        $ck = $current[0];
                        if(isset($closed[$ck])){
                                continue; // stale duplicate entry
                        }
                        $closed[$ck] = true;
                        $cx = $current[1];
                        $cy = $current[2];
                        $cz = $current[3];

                        if($cx === $ex and $cz === $ez and abs($cy - $ey) <= 1){
                                // rebuild (bounded - the closed set guarantees
                                // an acyclic cameFrom chain, the counter is a
                                // second belt-and-braces guard)
                                $path = [];
                                $key = $ck;
                                $guard = 0;
                                while(isset($cameFrom[$key])){
                                        list($px, $py, $pz) = explode(",", $key);
                                        $path[] = new Vector3($px + 0.5, (float) $py, $pz + 0.5);
                                        $key = $cameFrom[$key];
                                        if(++$guard > self::MAX_ASTAR_NODES){
                                                break;
                                        }
                                }
                                $path = array_reverse($path);
                                array_shift($path); // drop the node we already stand on
                                return $path;
                        }

                        if(++$expanded > self::MAX_ASTAR_NODES){
                                return null;
                        }

                        foreach([[-1, 0], [1, 0], [0, -1], [0, 1], [-1, -1], [-1, 1], [1, -1], [1, 1]] as $d){
                                $nx = $cx + $d[0];
                                $nz = $cz + $d[1];

                                if($d[0] !== 0 and $d[1] !== 0){
                                        /*
                                         * No corner cutting: a diagonal step
                                         * requires BOTH adjacent cardinal
                                         * cells to be walkable, like the
                                         * binary's pathfinder. Mobs otherwise
                                         * wedge themselves into inner corners
                                         * and jump in place against them.
                                         */
                                        if($this->standableY($cx + $d[0], $cy, $cz) === null or $this->standableY($cx, $cy, $cz + $d[1]) === null){
                                                continue;
                                        }
                                }

                                for($dy = 1; $dy >= -3; $dy--){
                                        $ny = $this->standableY($nx, $cy + $dy, $nz);
                                        if($ny !== null and abs($ny - $cy) <= 1){
                                                $nkey = "$nx,$ny,$nz";
                                                if(isset($closed[$nkey])){
                                                        break;
                                                }
                                                $cost = $gScore[$ck] + (($d[0] !== 0 and $d[1] !== 0) ? 1.414 : 1.0) + abs($dy) * 0.5;
                                                if(!isset($gScore[$nkey]) or $cost < $gScore[$nkey]){
                                                        $gScore[$nkey] = $cost;
                                                        $cameFrom[$nkey] = $ck;
                                                        $h = abs($ex - $nx) + abs($ez - $nz);
                                                        $open[] = [$nkey, $nx, $ny, $nz, $cost + $h * 1.1];
                                                }
                                                break;
                                        }
                                }
                        }
                }
                return null;
        }
}
