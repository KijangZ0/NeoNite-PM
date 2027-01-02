<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_| |_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
*/

namespace pocketmine\block;

use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\level\Level;
use pocketmine\level\particle\SmokeParticle;
use pocketmine\level\sound\FizzSound;
use pocketmine\math\Vector3;

/*
 * Liquid - a faithful PHP port of the MCPE 0.14.3 liquid engine
 * (libminecraftpe.so):
 *
 *   LiquidBlockDynamic::tick               addr 0x005ac0e0
 *   LiquidBlockDynamic::_getSpread         addr 0x005abfbc
 *   LiquidBlockDynamic::_getSlopeDistance  addr 0x005abe80
 *   LiquidBlockDynamic::_getHighest        addr 0x005abcfc
 *   LiquidBlockDynamic::_canSpreadTo       addr 0x005abd78
 *   LiquidBlockDynamic::_trySpreadTo       addr 0x005abdc8
 *   LiquidBlockDynamic::_spread            addr 0x005abc88
 *   LiquidBlock::solidify                  addr 0x005ab5f0
 *   LiquidBlock::trySpreadFire             addr 0x005aadd8
 *   LiquidBlock::getTickDelay              addr 0x005ab140
 *
 * Block ids: flowing water 8, still water 9, flowing lava 10, still
 * lava 11 (LiquidBlockDynamic::_setStatic is "this->id + 1",
 * LiquidBlockStatic::_setDynamic is "this->id - 1").
 *
 * Deviations from the vanilla binary, all deliberate:
 *   - The world generator now places the FLOWING ids (8 / 10) only,
 *     so _setStatic is not ported: a settled liquid simply stops
 *     re-scheduling itself and stays a flowing block with the level
 *     it settled on.  A still block that receives a neighbour update
 *     is converted to flowing (StillWater / StillLava - vanilla
 *     LiquidBlockStatic::neighborChanged -> _setDynamic).
 *   - BlockSource::setBlockAndData(..., 3) maps to
 *     Level::setBlock(..., false, false) + an explicit updateAround():
 *     the heavy per-setBlock light recalculation is skipped (the
 *     0.14 client computes lighting locally) but neighbours still
 *     receive BLOCK_UPDATE_NORMAL so the flow / drain chain reaction
 *     works like vanilla's updateNeighborsAt.
 *   - Flow tables (isBlockingId / flammable) are cached per block id
 *     instead of building Block objects on every query - the old
 *     PMMP engine created thousands of Block objects per tick, which
 *     together with Level only processing ONE scheduled update per
 *     tick made draining and flowing "hella slow".
 */

abstract class Liquid extends Transparent{

        /** @var Vector3 */
        private $temporalVector = null;

        public function hasEntityCollision(){
                return true;
        }

        public function isBreakable(Item $item){
                return false;
        }

        public function canBeReplaced(){
                return true;
        }

        public function isSolid(){
                return false;
        }

        /* ----------------------------------------------------------------
         * id helpers - instance based so StillWater/StillLava (which
         * subclass Water/Lava and only override $id) resolve to the
         * same pair the dynamic blocks use.
         * ---------------------------------------------------------------- */

        /**
         * The FLOWING block id of this liquid (water 8, lava 10) -
         * LiquidBlockDynamic's mId, i.e. "(this->id - 1)" in the
         * vanilla static classes.
         *
         * @return int
         */
        public function getFlowingId(){
                return $this instanceof Lava ? Block::LAVA : Block::WATER;
        }

        /**
         * The STILL block id of this liquid (water 9, lava 11).
         *
         * @return int
         */
        public function getStillId(){
                return $this instanceof Lava ? Block::STILL_LAVA : Block::STILL_WATER;
        }

        /**
         * LiquidBlock::getDepth - the "depth"/decay value of a position:
         * the block meta if it is the same liquid, -1 otherwise
         * (vanilla returns 0xffffffff for other materials).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         *
         * @return int
         */
        protected function getDepthAt($x, $y, $z){
                if($y < 0 or $y > 127){
                        return -1;
                }
                $level = $this->getLevel();
                $id = $level->getBlockIdAt($x, $y, $z);
                if($id === $this->getFlowingId() or $id === $this->getStillId()){
                        return $level->getBlockDataAt($x, $y, $z);
                }
                return -1;
        }

        /**
         * Out-of-world lookups (y < 0 / y > 127) count as blocking -
         * the world border acts like a solid floor.
         *
         * @param int $x
         * @param int $y
         * @param int $z
         *
         * @return bool
         */
        protected function isBlockingAt($x, $y, $z){
                if($y < 0 or $y > 127){
                        return true;
                }
                return self::isBlockingId($this->getLevel()->getBlockIdAt($x, $y, $z));
        }

        /**
         * A scratch Vector3 for the setBlock() calls of the tick.
         *
         * @param int $x
         * @param int $y
         * @param int $z
         *
         * @return \pocketmine\math\Vector3
         */
        protected function vec($x, $y, $z){
                return $this->temporalVector === null
                                ? ($this->temporalVector = new Vector3($x, $y, $z))
                                : $this->temporalVector->setComponents($x, $y, $z);
        }

        /**
         * Material == this material (flowing or still variant).
         *
         * @param int $id
         *
         * @return bool
         */
        protected function isMyLiquidId($id){
                return $id === $this->getFlowingId() or $id === $this->getStillId();
        }

        /**
         * Material == lava (type 6).  Vanilla blocks water from
         * spreading into ANY lava, while lava itself happily flows
         * into water (fizzling it away).
         *
         * @param int $id
         *
         * @return bool
         */
        protected static function isAnyLavaId($id){
                return $id === Block::LAVA or $id === Block::STILL_LAVA;
        }

        /**
         * LiquidBlockDynamic::_isWaterBlocking - Material::isSolid of the
         * block registry, cached per id (the registry prototypes are
         * stateless for this call).  Unknown ids count as blocking.
         *
         * @param int $id
         *
         * @return bool
         */
        protected static function isBlockingId($id){
                if($id === null){
                        return true;
                }
                if(!isset(self::$solidTable[$id])){
                        $class = Block::$list[$id];
                        self::$solidTable[$id] = $class !== null ? (new $class)->isSolid() : true;
                }
                return self::$solidTable[$id];
        }

        /**
         * The 0.14 flammable blocks (Material::isFlammable) used by
         * LiquidBlock::trySpreadFire.
         *
         * @param int $id
         *
         * @return bool
         */
        protected static function isFlammableId($id){
                return isset(self::$flammableTable[$id]);
        }

        /** @var bool[] per-id Material::isSolid cache */
        private static $solidTable = [];

        /** @var bool[] the 0.14 flammable block ids */
        private static $flammableTable = [
                Block::PLANKS => true,
                Block::SAPLING => true,
                Block::WOOD => true,
                Block::LEAVES => true,
                Block::TALL_GRASS => true,
                Block::DEAD_BUSH => true,
                Block::WOOL => true,
                Block::DANDELION => true,
                Block::POPPY => true,
                Block::TNT => true,
                Block::BOOKSHELF => true,
                Block::VINES => true,
        ];

        /* ----------------------------------------------------------------
         * rendering / entity helpers (unchanged PMMP behaviour)
         * ---------------------------------------------------------------- */

        public function getFluidHeightPercent(){
                $d = $this->meta;
                if($d >= 8){
                        $d = 0;
                }

                return ($d + 1) / 9;
        }

        protected function getFlowDecay(Vector3 $pos){
                if(!($pos instanceof Block)){
                        $pos = $this->getLevel()->getBlock($pos);
                }

                if($pos->getId() !== $this->getId()){
                        return -1;
                }else{
                        return $pos->getDamage();
                }
        }

        protected function getEffectiveFlowDecay(Vector3 $pos){
                if(!($pos instanceof Block)){
                        $pos = $this->getLevel()->getBlock($pos);
                }

                if($pos->getId() !== $this->getId()){
                        return -1;
                }

                $decay = $pos->getDamage();

                if($decay >= 8){
                        $decay = 0;
                }

                return $decay;
        }

        public function getFlowVector(){
                $vector = new Vector3(0, 0, 0);

                if($this->temporalVector === null){
                        $this->temporalVector = new Vector3(0, 0, 0);
                }

                $decay = $this->getEffectiveFlowDecay($this);

                for($j = 0; $j < 4; ++$j){

                        $x = $this->x;
                        $y = $this->y;
                        $z = $this->z;

                        if($j === 0){
                                --$x;
                        }elseif($j === 1){
                                ++$x;
                        }elseif($j === 2){
                                --$z;
                        }elseif($j === 3){
                                ++$z;
                        }
                        $sideBlock = $this->getLevel()->getBlock($this->temporalVector->setComponents($x, $y, $z));
                        $blockDecay = $this->getEffectiveFlowDecay($sideBlock);

                        if($blockDecay < 0){
                                if(!$sideBlock->canBeFlowedInto()){
                                        continue;
                                }

                                $blockDecay = $this->getEffectiveFlowDecay($this->getLevel()->getBlock($this->temporalVector->setComponents($x, $y - 1, $z)));

                                if($blockDecay >= 0){
                                        $realDecay = $blockDecay - ($decay - 8);
                                        $vector->x += ($sideBlock->x - $this->x) * $realDecay;
                                        $vector->y += ($sideBlock->y - $this->y) * $realDecay;
                                        $vector->z += ($sideBlock->z - $this->z) * $realDecay;
                                }

                                continue;
                        }else{
                                $realDecay = $blockDecay - $decay;
                                $vector->x += ($sideBlock->x - $this->x) * $realDecay;
                                $vector->y += ($sideBlock->y - $this->y) * $realDecay;
                                $vector->z += ($sideBlock->z - $this->z) * $realDecay;
                        }
                }

                if($this->getDamage() >= 8){
                        $falling = false;

                        if(!$this->getLevel()->getBlock($this->temporalVector->setComponents($this->x, $this->y, $this->z - 1))->canBeFlowedInto()){
                                $falling = true;
                        }elseif(!$this->getLevel()->getBlock($this->temporalVector->setComponents($this->x, $this->y, $this->z + 1))->canBeFlowedInto()){
                                $falling = true;
                        }elseif(!$this->getLevel()->getBlock($this->temporalVector->setComponents($this->x - 1, $this->y, $this->z))->canBeFlowedInto()){
                                $falling = true;
                        }elseif(!$this->getLevel()->getBlock($this->temporalVector->setComponents($this->x + 1, $this->y, $this->z))->canBeFlowedInto()){
                                $falling = true;
                        }elseif(!$this->getLevel()->getBlock($this->temporalVector->setComponents($this->x, $this->y + 1, $this->z - 1))->canBeFlowedInto()){
                                $falling = true;
                        }elseif(!$this->getLevel()->getBlock($this->temporalVector->setComponents($this->x, $this->y + 1, $this->z + 1))->canBeFlowedInto()){
                                $falling = true;
                        }elseif(!$this->getLevel()->getBlock($this->temporalVector->setComponents($this->x - 1, $this->y + 1, $this->z))->canBeFlowedInto()){
                                $falling = true;
                        }elseif(!$this->getLevel()->getBlock($this->temporalVector->setComponents($this->x + 1, $this->y + 1, $this->z))->canBeFlowedInto()){
                                $falling = true;
                        }

                        if($falling){
                                $vector = $vector->normalize()->add(0, -6, 0);
                        }
                }

                return $vector->normalize();
        }

        public function addVelocityToEntity(Entity $entity, Vector3 $vector){
                $flow = $this->getFlowVector();
                $vector->x += $flow->x;
                $vector->y += $flow->y;
                $vector->z += $flow->z;
        }

        /**
         * LiquidBlock::getTickDelay - addr 0x005ab140: water 5 ticks,
         * lava 30 ticks in the overworld and 10 in the ultra-warm
         * (Nether) dimension.
         *
         * @return int
         */
        public function tickRate() : int{
                if($this instanceof Water){
                        return 5;
                }elseif($this instanceof Lava){
                        return $this->getLevel()->getDimension() === Level::DIMENSION_NETHER ? 10 : 30;
                }

                return 0;
        }

        public function getHardness() {
                return 100;
        }

        public function getBoundingBox(){
                return null;
        }

        public function getDrops(Item $item) : array {
                return [];
        }

        /**
         * Creates fizzing sound and smoke. Used when lava flows over block or mixes with water.
         *
         * @param Vector3 $pos
         */
        protected function triggerLavaMixEffects(Vector3 $pos){
                $this->getLevel()->addSound(new FizzSound($pos->add(0.5, 0.5, 0.5), 2.5 + mt_rand(0, 1000) / 1000 * 0.8));

                for($i = 0; $i < 8; ++$i){
                        $this->getLevel()->addParticle(new SmokeParticle($pos->add(mt_rand(0, 80) / 100, 0.5, mt_rand(0, 80) / 100)));
                }
        }

        /* ==================================================================
         * the flow engine - LiquidBlockDynamic port
         * ================================================================== */

        /**
         * LiquidBlockDynamic::tick - addr 0x005ac0e0.  The whole
         * flow/drain state machine:
         *
         *   - source blocks (depth 0) settle (stop ticking) unless
         *     they can pour down; the vanilla binary turns them into
         *     their still variant here, we keep them flowing
         *   - flowing blocks recompute their level from the
         *     horizontal neighbours (_getHighest, +dropOff) and the
         *     block above (falling bit 0x8)
         *   - water with two adjacent sources and a solid/water-source
         *     floor becomes a source itself
         *   - nothing left to feed from -> AIR (this is the drain)
         *   - pour down when possible, otherwise spread sideways only
         *     along the directions closest to a hole (_getSpread)
         *
         * @param int $type
         *
         * @return int|void
         */
        public function onUpdate($type){
                $level = $this->getLevel();

                if($type !== Level::BLOCK_UPDATE_SCHEDULED){
                        if($type === Level::BLOCK_UPDATE_NORMAL){
                                /* LiquidBlock::neighborChanged / onPlace ->
                                 * LiquidBlock::solidify for lava, wake-up for
                                 * everything. */
                                $this->checkForHarden();
                                $level->scheduleUpdate($this, $this->tickRate());
                        }
                        return;
                }

                if($this->getLevel() === null or $this->y < 0 or $this->y > 127){
                        return;
                }

                $x = (int) $this->x;
                $y = (int) $this->y;
                $z = (int) $this->z;

                $isLava = $this instanceof Lava;
                $isWater = $this instanceof Water;

                $dropOff = 1;                                 /* water drop-off; lava 2 overworld, 1 ultra-warm */
                if($isLava){
                        $dropOff = $level->getDimension() === Level::DIMENSION_NETHER ? 1 : 2;
                }

                if($isLava){
                        $this->trySpreadFire();
                }

                $tickDelay = $this->tickRate();
                $depth = $this->getDepthAt($x, $y, $z);
                $newDepth = 0;                                /* "uVar7" */

                if($depth < 1){
                        /* ------------------------------------------------
                         * source block (depth 0) or the block is gone (-1)
                         * ------------------------------------------------ */
                        if($depth !== 0){
                                return;                       /* replaced by something else */
                        }

                        /* vanilla calls _setStatic here (the source turns
                         * into its still variant, i.e. stops ticking); we
                         * keep the FLOWING id and simply never re-schedule
                         * ourselves - then fall through to the pour /
                         * side-spread below so a fresh source still flows
                         * out once.  Neighbour changes wake it again. */
                        $newDepth = 0;
                }else{
                        /* ------------------------------------------------
                         * flowing block - recompute the level
                         * ------------------------------------------------ */
                        $numSources = 0;
                        $min = $this->getHighest($x - 1, $y, $z, -100, $numSources);
                        $min = $this->getHighest($x + 1, $y, $z, $min, $numSources);
                        $min = $this->getHighest($x, $y, $z - 1, $min, $numSources);
                        $min = $this->getHighest($x, $y, $z + 1, $min, $numSources);

                        $newDepth = $min + $dropOff;
                        if($newDepth > 7 or $min < 0){
                                $newDepth = -1;               /* no neighbour feeds us */
                        }

                        if($y < 127){
                                $above = $this->getDepthAt($x, $y + 1, $z);
                                if($above >= 0){
                                        $newDepth = $above < 8 ? $above + 8 : $above;  /* falling column */
                                }
                        }

                        if($numSources >= 2 and $isWater){
                                /* the infinite-source rule (material type 5
                                 * only): solid floor or own source below */
                                if($y === 0){
                                        $newDepth = 0;         /* world floor counts as solid */
                                }else{
                                        $belowId = $level->getBlockIdAt($x, $y - 1, $z);
                                        if(self::isBlockingId($belowId)
                                                        or ($this->isMyLiquidId($belowId) and $level->getBlockDataAt($x, $y - 1, $z) === 0)){
                                                $newDepth = 0; /* become a source */
                                        }
                                }
                        }

                        /* the lava trickle: a growing overworld lava
                         * flow waits 4x longer 3 out of 4 times */
                        if($isLava and $level->getDimension() !== Level::DIMENSION_NETHER){
                                $hold = $depth < 8 ? $newDepth : $depth;
                                if($hold < 8 and $newDepth > $depth and mt_rand(0, 3) !== 0){
                                        $tickDelay *= 4;
                                }
                        }

                        /* settled ($newDepth === $depth): vanilla converts
                         * the block to its still variant (_setStatic) which
                         * stops future ticks; we skip the re-schedule and
                         * fall straight through to the pour / spread so the
                         * flow keeps advancing from this level one last
                         * time - exactly like the vanilla tail does. */
                }

                /* --------------------------------------------------------
                 * apply the new level (code_r0x005bc26c)
                 * -------------------------------------------------------- */
                if($newDepth !== $depth){
                        if($newDepth < 0){
                                /* drain: nothing feeds this block any more.
                                 * Vanilla removes it and still pours one
                                 * last falling block below (level -1+8 = 7). */
                                $level->setBlock($this, new Air(), false, false);
                                $this->wakeNeighbors($x, $y, $z);
                                if(!$this->canSpreadTo($x, $y - 1, $z)){
                                        return;
                                }
                                $this->pourDown($x, $y, $z, -1, $tickDelay);
                                return;
                        }

                        $level->setBlock($this, Block::get($this->getFlowingId(), $newDepth), false, false);
                        $this->wakeNeighbors($x, $y, $z);
                        $level->scheduleUpdate($this, $tickDelay);
                }

                /* --------------------------------------------------------
                 * pour down, or spread sideways towards the hole
                 * (LiquidBlockDynamic::tick tail)
                 * -------------------------------------------------------- */
                if($this->canSpreadTo($x, $y - 1, $z)){
                        $this->pourDown($x, $y, $z, $newDepth, $tickDelay);
                        return;
                }

                $sideLevel = 0;

                if($newDepth !== 0){
                        /* flowing blocks only spread sideways when they
                         * can't fall and sit on something blocking */
                        if($y === 0 or self::isBlockingId($level->getBlockIdAt($x, $y - 1, $z))){
                                $dirs = $this->getSpread($x, $y, $z);
                                if($newDepth < 8){
                                        $sideLevel = $newDepth + $dropOff;
                                        if($sideLevel > 7){
                                                return;
                                        }
                                }else{
                                        $sideLevel = 1;        /* landed falling column */
                                }
                        }else{
                                return;                        /* same liquid / lava below - nothing to do */
                        }
                }else{
                        /* a (re-created) source spreads at drop-off level */
                        $dirs = $this->getSpread($x, $y, $z);
                        $sideLevel = $dropOff;
                }

                if($dirs[0]){
                        $this->trySpreadTo($x - 1, $y, $z, $sideLevel, $tickDelay);
                }
                if($dirs[1]){
                        $this->trySpreadTo($x + 1, $y, $z, $sideLevel, $tickDelay);
                }
                if($dirs[2]){
                        $this->trySpreadTo($x, $y, $z - 1, $sideLevel, $tickDelay);
                }
                if($dirs[3]){
                        $this->trySpreadTo($x, $y, $z + 1, $sideLevel, $tickDelay);
                }
        }

        /**
         * LiquidBlockDynamic::_spread tail / code_r0x005bc3ec: pour into
         * the block below.  Lava falling onto water turns the water
         * into smooth stone with a fizz; everything else falls with
         * the falling bit (level | 8, or level + 8 while below 8).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         * @param int $fromLevel the level of the liquid pouring down
         * @param int $tickDelay
         */
        protected function pourDown($x, $y, $z, $fromLevel, $tickDelay){
                $level = $this->getLevel();

                if($this instanceof Lava){
                        $belowId = $level->getBlockIdAt($x, $y - 1, $z);
                        if($belowId === Block::WATER or $belowId === Block::STILL_WATER){
                                $level->setBlock($this->vec($x, $y - 1, $z), Block::get(Block::STONE, 0), false, false);
                                $this->wakeNeighbors($x, $y - 1, $z);
                                $this->triggerLavaMixEffects(new Vector3($x, $y - 1, $z));
                                return;
                        }
                }

                $fallLevel = $fromLevel < 8 ? $fromLevel + 8 : $fromLevel;
                $this->trySpreadTo($x, $y - 1, $z, $fallLevel, $tickDelay);
        }

        /**
         * LiquidBlockDynamic::_getHighest - addr 0x005abcfc: the depth of a
         * horizontal neighbour, counting sources (and falling blocks,
         * clamped like the vanilla binary) and remembering how many
         * sources were seen; -1 / $unset handling via the -100 sentinel.
         *
         * @param int   $x
         * @param int   $y
         * @param int   $z
         * @param int   $current
         * @param int   $numSources (reference, counts level-0 neighbours)
         *
         * @return int
         */
        protected function getHighest($x, $y, $z, $current, &$numSources){
                $depth = $this->getDepthAt($x, $y, $z);
                if($depth < 0){
                        return $current;
                }
                if($depth === 0){
                        ++$numSources;
                }elseif($depth > 7){
                        $depth = 0;                           /* falling neighbours feed like sources */
                }
                if($current >= 0 and $current <= $depth){
                        return $current;
                }
                return $depth;
        }

        /**
         * LiquidBlockDynamic::_canSpreadTo - addr 0x005abd78: the target
         * must exist, not block liquids, not be my own material and not
         * be lava (water never enters lava; lava never enters lava -
         * but it DOES enter water, fizzling).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         *
         * @return bool
         */
        protected function canSpreadTo($x, $y, $z){
                if($y < 0 or $y > 127){
                        return false;
                }
                $level = $this->getLevel();
                $id = $level->getBlockIdAt($x, $y, $z);
                if(self::isBlockingId($id)){
                        return false;
                }
                if(self::isAnyLavaId($id)){
                        return false;
                }
                if($this->isMyLiquidId($id)){
                        return false;
                }
                return true;
        }

        /**
         * LiquidBlockDynamic::_trySpreadTo - addr 0x005abdc8: destroy /
         * burn what stands in the way, then place the liquid.
         *
         * @param int $x
         * @param int $y
         * @param int $z
         * @param int $newLevel
         * @param int $tickDelay
         */
        protected function trySpreadTo($x, $y, $z, $newLevel, $tickDelay){
                if(!$this->canSpreadTo($x, $y, $z)){
                        return;
                }

                $level = $this->getLevel();
                $idAt = $level->getBlockIdAt($x, $y, $z);
                if($idAt !== Block::AIR){
                        if($this instanceof Lava){
                                /* lava burns the block away */
                                $this->triggerLavaMixEffects(new Vector3($x, $y, $z));
                        }else{
                                /* water washes it away (with drops, like
                                 * the old PMMP engine) */
                                $level->useBreakOn(new Vector3($x, $y, $z));
                        }
                }

                $this->spreadTo($x, $y, $z, $newLevel, $tickDelay);
        }

        /**
         * LiquidBlockDynamic::_spread - addr 0x005abc88: place the block
         * and notify the neighbours + the tick queue.
         *
         * @param int $x
         * @param int $y
         * @param int $z
         * @param int $newLevel
         * @param int $tickDelay
         */
        protected function spreadTo($x, $y, $z, $newLevel, $tickDelay){
                $level = $this->getLevel();
                $pos = new Vector3($x, $y, $z);
                $level->setBlock($pos, Block::get($this->getFlowingId(), $newLevel), false, false);
                $this->wakeNeighbors($x, $y, $z);
                $level->scheduleUpdate($pos, $tickDelay);
        }

        /**
         * BlockSource::updateNeighborsAt - wake the 6 neighbours with a
         * BLOCK_UPDATE_NORMAL (this is what makes drains cascade like
         * vanilla instead of leaving frozen steps behind).
         *
         * @param int $x
         * @param int $y
         * @param int $z
         */
        protected function wakeNeighbors($x, $y, $z){
                $this->getLevel()->updateAround($this->temporalVector === null
                                ? new Vector3($x, $y, $z)
                                : $this->temporalVector->setComponents($x, $y, $z));
        }

        /**
         * LiquidBlockDynamic::_getSpread - addr 0x005abfbc: for each of the
         * four horizontal directions the cost of reaching a hole (0 =
         * hole right next to the liquid, 1000 = blocked / a source of
         * our own liquid), then every direction with the minimal cost
         * is a spread direction.
         *
         * @param int $x
         * @param int $y
         * @param int $z
         *
         * @return bool[] [x-1, x+1, z-1, z+1]
         */
        protected function getSpread($x, $y, $z){
                $level = $this->getLevel();
                $cost = [1000, 1000, 1000, 1000];

                for($j = 0; $j < 4; ++$j){
                        $nx = $x + ($j === 0 ? -1 : ($j === 1 ? 1 : 0));
                        $nz = $z + ($j === 2 ? -1 : ($j === 3 ? 1 : 0));

                        $id = $level->getBlockIdAt($nx, $y, $nz);
                        if(self::isBlockingId($id)){
                                continue;
                        }
                        /* a source of our own liquid is a wall for the search */
                        if($this->isMyLiquidId($id) and $level->getBlockDataAt($nx, $y, $nz) === 0){
                                continue;
                        }

                        if(!$this->isBlockingAt($nx, $y - 1, $nz)){
                                $cost[$j] = 0;                 /* hole right next to us */
                        }else{
                                $cost[$j] = $this->getSlopeDistance($nx, $y, $nz, 1, $j);
                        }
                }

                $min = min($cost);

                return [
                        $cost[0] === $min,
                        $cost[1] === $min,
                        $cost[2] === $min,
                        $cost[3] === $min,
                ];
        }

        /**
         * LiquidBlockDynamic::_getSlopeDistance - addr 0x005abe80: BFS up
         * to 4 blocks away looking for a hole the liquid can fall
         * into, never flowing back into the direction we came from.
         *
         * @param int $x
         * @param int $y
         * @param int $z
         * @param int $distance
         * @param int $incomingDir direction we entered this cell from
         *
         * @return int 1000 when no hole is reachable within range
         */
        protected function getSlopeDistance($x, $y, $z, $distance, $incomingDir){
                $level = $this->getLevel();
                $best = 1000;

                for($j = 0; $j < 4; ++$j){
                        if(($j === 0 and $incomingDir === 1) or ($j === 1 and $incomingDir === 0)
                                        or ($j === 2 and $incomingDir === 3) or ($j === 3 and $incomingDir === 2)){
                                continue;                     /* don't flow backwards */
                        }

                        $nx = $x + ($j === 0 ? -1 : ($j === 1 ? 1 : 0));
                        $nz = $z + ($j === 2 ? -1 : ($j === 3 ? 1 : 0));

                        $id = $level->getBlockIdAt($nx, $y, $nz);
                        if(self::isBlockingId($id)){
                                continue;
                        }
                        if($this->isMyLiquidId($id) and $level->getBlockDataAt($nx, $y, $nz) === 0){
                                continue;
                        }

                        if(!$this->isBlockingAt($nx, $y - 1, $nz)){
                                return $distance;             /* found the hole */
                        }

                        if($distance < 4){
                                $r = $this->getSlopeDistance($nx, $y, $nz, $distance + 1, $j);
                                if($r <= $best){
                                        $best = $r;
                                }
                        }
                }

                return $best;
        }

        /**
         * LiquidBlock::solidify - addr 0x005ab5f0 (called from
         * LiquidBlock::onPlace / neighborChanged, addr 0x005ab6b4 /
         * 0x005ab6b0): when LAVA sees water at or above its own level,
         * the lava hardens - a lava source becomes obsidian, flowing
         * lava (level <= 4) becomes cobblestone, deeper flows just
         * fizz.  Water never hardens.
         */
        protected function checkForHarden(){
                if(!$this instanceof Lava){
                        return;
                }

                $level = $this->getLevel();
                $x = (int) $this->x;
                $y = (int) $this->y;
                $z = (int) $this->z;

                for($side = 0; $side <= 4; ++$side){
                        /* 0..3 = the four horizontal sides, 4 = above;
                         * a water neighbour BELOW never hardens lava */
                        $nx = $x + ($side === 0 ? -1 : ($side === 1 ? 1 : 0));
                        $ny = $y + ($side === 4 ? 1 : 0);
                        $nz = $z + ($side === 2 ? -1 : ($side === 3 ? 1 : 0));

                        if($ny < 0 or $ny > 127){
                                continue;
                        }

                        $id = $level->getBlockIdAt($nx, $ny, $nz);
                        if($id === Block::WATER or $id === Block::STILL_WATER){
                                if($this->getDamage() === 0){
                                        $level->setBlock($this, Block::get(Block::OBSIDIAN, 0), false, false);
                                }elseif($this->getDamage() <= 4){
                                        $level->setBlock($this, Block::get(Block::COBBLESTONE, 0), false, false);
                                }else{
                                        return;               /* too shallow to harden */
                                }
                                $this->wakeNeighbors($x, $y, $z);
                                $this->triggerLavaMixEffects(new Vector3($x, $y, $z));
                                return;
                        }
                }
        }

        /**
         * LiquidBlock::trySpreadFire - addr 0x005aadd8: every lava tick
         * has a 1-in-3 chance to try igniting the flammable blocks of
         * the 3x3x3 neighbourhood (10 attempts, fire replaces the
         * flammable block like the vanilla binary does).  Vanilla
         * skips this while the world is insta-ticking (generation);
         * scheduled updates only ever run on live worlds here, so
         * the guard is inherent.
         */
        protected function trySpreadFire(){
                if(mt_rand(0, 2) !== 0){
                        return;
                }

                $level = $this->getLevel();
                if(!$level->getServer()->fireSpread){
                        return;
                }

                $x = (int) $this->x;
                $y = (int) $this->y;
                $z = (int) $this->z;

                for($i = 0; $i < 10; ++$i){
                        $dx = mt_rand(-1, 1);
                        $dy = mt_rand(-1, 1);
                        $dz = mt_rand(-1, 1);
                        $tx = $x + $dx;
                        $ty = $y + $dy;
                        $tz = $z + $dz;
                        if($ty < 0 or $ty > 127){
                                continue;
                        }
                        $id = $level->getBlockIdAt($tx, $ty, $tz);
                        if(self::isFlammableId($id)){
                                $level->setBlock($this->vec($tx, $ty, $tz), Block::get(Block::FIRE, 0), true, true);
                                return;
                        }
                }
        }
}
