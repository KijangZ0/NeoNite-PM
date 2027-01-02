<?php

/*
 * RandomPos - PHP port of the MCPE 0.14.3 RandomPos generator.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   RandomPos::getPos(Vec3&, PathfinderMob&, int, int)          addr 0x004d7d14
 *   RandomPos::getPosTowards(Vec3&, PathfinderMob&, int, int,
 *                            Vec3 const&)                       addr 0x004d7ff8
 *   RandomPos::getPosAvoid(Vec3&, PathfinderMob&, int, int,
 *                          Vec3 const&)                         addr 0x004d81e4
 *   RandomPos::generateRandomPos(Vec3&, PathfinderMob&, int,
 *                                int, Vec3*)                     addr 0x004d79e0
 *   RandomPos::snapToGround(BlockPos&, PathfinderMob const&,
 *                           int)                                addr 0x004d7908
 *
 * generateRandomPos (10 attempts, the mob's own Random):
 *   - xz jitter and y jitter in [-range, range) via genrand % (2*range) - range
 *   - optional direction: candidates whose x/z dot product with the
 *     direction is negative are skipped (getPosTowards), or the
 *     direction is reversed (getPosAvoid, away from a point)
 *   - restriction (PathfinderMob): candidates near the restrict
 *     center are pulled towards it (the xz/2 bias in the listing)
 *   - snapToGround finds the standable height (walks down up to the
 *     y range, then up), keeping only positions with solid floor and
 *     2 air blocks
 *   - best candidate by PathfinderMob::_getWalkTargetValue
 *     (Monster override: 0.5 - light level)
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class RandomPos{

        /**
         * @param Creature $mob
         * @param int      $xz
         * @param int      $y
         *
         * @return Vector3|null
         */
        public static function getPos(Creature $mob, $xz, $y){
                return self::generateRandomPos($mob, $xz, $y, null);
        }

        /**
         * @param Creature $mob
         * @param int      $xz
         * @param int      $y
         * @param Vector3  $towards
         *
         * @return Vector3|null
         */
        public static function getPosTowards(Creature $mob, $xz, $y, Vector3 $towards){
                $dir = new Vector3($towards->x - $mob->x, $towards->y - $mob->y, $towards->z - $mob->z);
                return self::generateRandomPos($mob, $xz, $y, $dir);
        }

        /**
         * @param Creature $mob
         * @param int      $xz
         * @param int      $y
         * @param Vector3  $avoid
         *
         * @return Vector3|null
         */
        public static function getPosAvoid(Creature $mob, $xz, $y, Vector3 $avoid){
                $dir = new Vector3($mob->x - $avoid->x, $mob->y - $avoid->y, $mob->z - $avoid->z);
                return self::generateRandomPos($mob, $xz, $y, $dir);
        }

        /**
         * @param Creature   $mob
         * @param int        $xz
         * @param int        $y
         * @param Vector3|null $direction
         *
         * @return Vector3|null
         */
        private static function generateRandomPos(Creature $mob, $xz, $y, Vector3 $direction = null){
                $level = $mob->getLevel();
                $rand = $mob->aiRandom;

                // PathfinderMob::hasRestriction precheck (the bVar1 term)
                $restrictPull = false;
                if($mob->hasRestriction()){
                        $center = $mob->getRestrictCenter();
                        $dx = $center->x - $mob->x;
                        $dy = $center->y - $mob->y;
                        $dz = $center->z - $mob->z;
                        $radius = $mob->getRestrictRadius();
                        if($dx * $dx + $dy * $dy + 4.0 + $dz * $dz < ($radius + $xz) * ($radius + $xz)){
                                $restrictPull = true;
                        }
                }

                $bestWeight = -99999.0;
                $best = null;

                for($attempt = 0; $attempt < 10; $attempt++){
                        if($rand !== null){
                                $jx = ($rand->nextBoundedInt($xz * 2) - $xz);
                                $jy = ($rand->nextBoundedInt($y * 2) - $y);
                                $jz = ($rand->nextBoundedInt($xz * 2) - $xz);
                                $bias = $rand->nextBoundedInt((int) ($xz / 2));
                        }else{
                                $jx = mt_rand(-$xz, $xz);
                                $jy = mt_rand(-$y, $y);
                                $jz = mt_rand(-$xz, $xz);
                                $bias = mt_rand(0, (int) ($xz / 2));
                        }

                        if($direction !== null and ($jx * $direction->x + $jz * $direction->z) < 0.0){
                                continue;
                        }

                        $bx = (int) floor($mob->x) + $jx;
                        $by = (int) floor($mob->y) + $jy;
                        $bz = (int) floor($mob->z) + $jz;

                        if($restrictPull and $xz >= 2){
                                // bias the candidate towards the restrict center
                                if($bx < $center->x){
                                        $bx += $bias;
                                }else{
                                        $bx -= $bias;
                                }
                                if($bz < $center->z){
                                        $bz += $bias;
                                }else{
                                        $bz -= $bias;
                                }
                        }

                        if(!$level->isChunkLoaded($bx >> 4, $bz >> 4)){
                                continue; // unloaded chunks read as air - never a valid target
                        }

                        $snapped = self::snapToGround($mob, $bx, $by, $bz, $y);
                        if($snapped === null){
                                continue;
                        }

                        if(!$restrictPull or $mob->isWithinRestriction(new Vector3($snapped[0], $snapped[1], $snapped[2]))){
                                $weight = $mob->getWalkTargetValue($snapped[0], $snapped[1], $snapped[2]);
                                if($weight > $bestWeight){
                                        $bestWeight = $weight;
                                        $best = new Vector3($snapped[0] + 0.5, $snapped[1], $snapped[2] + 0.5);
                                }
                        }
                }

                return $best;
        }

        /**
         * @param Creature $mob
         * @param int      $x
         * @param int      $y
         * @param int      $z
         * @param int      $range
         *
         * @return array|null [x, y, z] of the standable position
         */
        private static function snapToGround(Creature $mob, $x, $y, $z, $range){
                $level = $mob->getLevel();

                $floorSolid = $mob->whatBlock($level, new Vector3($x, $y - 1, $z)) === "block";
                $hereOpen = $mob->whatBlock($level, new Vector3($x, $y, $z)) === "air"
                        and $mob->whatBlock($level, new Vector3($x, $y + 1, $z)) !== "block";

                if($floorSolid and $hereOpen){
                        return [$x, $y, $z];
                }

                // walk down first
                $minY = ((int) $mob->y) - $range;
                for($cy = $y - 1; $cy >= $minY; $cy--){
                        $solid = $mob->whatBlock($level, new Vector3($x, $cy - 1, $z)) === "block";
                        $open = $mob->whatBlock($level, new Vector3($x, $cy, $z)) === "air"
                                and $mob->whatBlock($level, new Vector3($x, $cy + 1, $z)) !== "block";
                        if($solid and $open){
                                return [$x, $cy, $z];
                        }
                }

                // then walk up
                $maxY = ((int) $mob->y) + $range;
                for($cy = $y + 1; $cy <= $maxY; $cy++){
                        $solid = $mob->whatBlock($level, new Vector3($x, $cy - 1, $z)) === "block";
                        $open = $mob->whatBlock($level, new Vector3($x, $cy, $z)) === "air"
                                and $mob->whatBlock($level, new Vector3($x, $cy + 1, $z)) !== "block";
                        if($solid and $open){
                                return [$x, $cy, $z];
                        }
                }

                return null;
        }
}
