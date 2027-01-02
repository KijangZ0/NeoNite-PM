<?php

/*
 * LargeCaveFeature - faithful port of MCPE 0.14.3's LargeCaveFeature
 * (libminecraftpe.so) - the 0.14.3 overworld cave system:
 *
 *   LargeCaveFeature::addFeature(LevelChunk&, BiomeSource*, Random&, int, int)
 *                                                  addr 0x006228c8
 *   LargeCaveFeature::isDiggable(int, int)         addr 0x00605700
 *   LargeCaveFeature::addRoom(Random&, LevelChunk&, Vec3 const&)
 *                                                  addr 0x00622728
 *   LargeCaveFeature::_thinSand(uint8_t*, int)     addr 0x006056d4
 *   LargeCaveFeature::addTunnel(Random&, LevelChunk&, Vec3 const&,
 *                               float, float, float, int, int, float)
 *                                                  addr 0x00621bd8
 *   plus the inherited LargeFeature machinery:
 *   LargeFeature::LargeFeature()                    addr 0x006057cc (+4 = 8)
 *   LargeFeature::apply(ChunkSource*, LevelChunk&, BiomeSource*, Random&)
 *                                                  addr 0x005ebe6c
 *   (driven from RandomLevelSource::postProcess     addr 0x00644528,
 *   in LEGACY (flag = 0) worlds, at RandomLevelSource+0x168)
 *
 * The vanilla integration (LargeFeature::apply): the target chunk is
 * postprocessed by scanning a 17x17 GRID of "region cells" (x, z in
 * [chunkX-8, chunkX+8] x [chunkZ-8, chunkZ+8], the +4 member = 8).
 * First the passed Random is re-seeded with the LEVEL SEED and two
 * scramble multipliers are drawn, A = (draw1>>2)*2+1, B = (draw2>>2)*2+1.
 * Then, for every cell, the SAME Random object is re-seeded with
 * worldSeed ^ (x*A + z*B)  (32-bit wrapping) and addFeature(chunk,
 * biomeSource, random, x, z) runs - so caves that START inside the
 * +-8 chunk neighbourhood can carve into the postprocessed chunk, and
 * every cell's stream is a pure function of (worldSeed, x, z).  The
 * start position itself is drawn INSIDE addFeature - there is no
 * region "start registry" to port.  applyToChunk() is that driver;
 * addFeature() is the directly callable single-cell entry.
 *
 * THE DRAW SEQUENCE (every genrand_int32, in exact vanilla order):
 *
 *  applyToChunk (LargeFeature::apply):
 *    2 draws after setSeed(worldSeed)      -> A, B (the scramble odds)
 *    then per cell: setSeed(worldSeed ^ (x*A + z*B)) and addFeature:
 *
 *  addFeature (from the passed [re-seeded] random):
 *    d1, d2, d3, d4;  if d4 % 15 != 0 -> stop (1-in-15 cells cave at all)
 *    count = d3 % ((d2 % ((d1 % 40) + 1)) + 1);  count == 0 -> stop
 *    per attempt (count times):
 *      d1..d4 -> startX = (d1 & 0xf) + cellX*16
 *                startY = d3 % (d2 % 120 + 8)
 *                startZ = (d4 & 0xf) + cellZ*16
 *      d5: if (d5 & 3) == 0  (1 in 4 attempts):
 *            addRoom:  1 draw (the room heading) -> addTunnel, which
 *                      itself consumes 1 seed draw + its local draws
 *            1 draw    -> tunnelCount = (draw & 3) + 1
 *          else tunnelCount = 1
 *      per tunnel: 4 draws -> yaw = r1*2pi, pitch = (r2 - 0.5)*0.25,
 *                   radius = r3 + r3 + r4 (nextFloat()*2 + nextFloat())
 *
 *  addTunnel (from its PASSED random: exactly ONE draw, the seed of a
 *  LOCAL MT19937 seeded with draw >> 1 - all further draws are local):
 *    1 draw   -> local seed
 *    if length < 1 (it always is from addFeature/addRoom):
 *      length = (8 - 1) * 16 = 112;  1 draw -> length -= draw % (112 >> 2)
 *    if length/2 != 0:  1 draw -> forkStep = draw % (length/2)
 *    1 draw -> the pitch shrink modifier (draw % 6 == 0 -> 0.92 else 0.7)
 *    per step (length - step iterations):
 *      6 draws -> pitchDrift = pitchDrift*0.9 + (r3+r3)*(r1-r2)
 *              -> yawDrift   = yawDrift*0.75 + r6*4*(r4-r5)
 *      at the fork step (non-room) with radiusScale > 1.0:
 *        1 draw -> child radius; child addTunnel (1 seed draw from the
 *        parent's local); 1 draw -> second child radius; second child
 *        addTunnel (1 seed draw); the parent RETURNS - the worm splits
 *        in two, the children re-walk from the same step with yaw
 *        -/+ pi/2 and pitch/3
 *      else (non-room): 1 draw, carve this step when (draw & 3) != 0
 *      rooms never roll - they carve every reached step and RETURN
 *      after the first carved box (a water hit aborts the box without
 *      the room-return, the room keeps walking)
 *
 *  The carve itself is drawless: a sin(pi*step/length)-shaped tunnel
 *  with radius = sinProfile*radiusScale + 1.5, cut per column by
 *  xz^2 < 1 and per cell by yDist > -0.7 (a walkable floor) and
 *  xz^2 + yDist^2 < 1;  any WATER (flowing or still) in the box's
 *  columns ABORTS the whole step's dig (caves never breach water);
 *  diggable = stone/dirt/grass/hardened clay/stained clay/sandstone/
 *  red sandstone/mycelium/podzol, plus sand unless STILL_WATER sits
 *  on it;  carving into SAND with 3 more sand above _thinSands the
 *  pile - the lowest sand above the hole turns into (red) sandstone
 *  so the ceiling cannot cave in;  cells at y <= 9 fill with STILL_LAVA
 *  instead of air;  dirt below a carved-through grass column turns
 *  back into grass.  NOTE: the vanilla carve loop tests the ellipse at
 *  block y but writes the pointer at y+1 (the decompile's pcVar21 is
 *  initialised one above the tested counter, and the LargeHellCaveFeature
 *  twin shows the same ptr = testY+1 invariant in both its carve paths) -
 *  that +1 skew is ported as-is.
 *
 *  Math::sin / Math::cos are the 65536-entry float32 table lookups
 *  (index = (int)(f * 10430.378 [+ 16384]) & 0xFFFF, VCVT.S32.F32
 *  truncation + saturation) - revealed by the LargeHellCaveFeature's
 *  inlined version of the same walk.
 *
 * RECONSTRUCTED (documented guesses - the Ghidra output lost these):
 *  - addRoom's addTunnel stack args: Ghidra recovered only ONE draw
 *    (the raw genrand converted straight to float - no nextFloat
 *    scaling - via VCVT.F32.U32) plus the r1-r3 register passthrough;
 *    the raw [0, 4.29e9) float cannot be the radius (rooms would void
 *    whole chunks), so it is fed to the room's yaw - and the ARM index
 *    conversion SATURATES, so the huge yaw looks up table slot 65535
 *    and the room advances ~0: a sphere of radius ROOM_RADIUS_SCALE +
 *    1.5 at the start pos.  The radius scale 6.0, pitch 0.0, step -1,
 *    length 0, yScale 1.0 are the reconstruction.
 *  - Feature::place(): LargeCaveFeature does not override the Feature
 *    virtual in the decompile - the class is only driven through
 *    LargeFeature::apply/addFeature.  place() here carves one worm out
 *    of (x, y, z) with addFeature's 4-draw tunnel header.
 *  - LevelChunk::deferLightEmitter for the lava floor has no PocketMine
 *    equivalent and is skipped (carved chunks are relit anyway).
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\F32;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class LargeCaveFeature extends Feature{

        /*
         * LargeFeature::LargeFeature (addr 0x006057cc) sets this->[+4] = 8 -
         * the region grid half-size AND the tunnel length source:
         * addTunnel's default length = (range - 1) * 16.
         */
        const RANGE = 8;

        /*
         * The reconstructed room radius scale (see the header note): the
         * carved room is a sphere of radius 6.0 + 1.5 = 7.5 blocks.
         */
        const ROOM_RADIUS_SCALE = 6.0;

        /** carveStep outcome: keep walking */
        const CARVE_WALK = 0;
        /** carveStep outcome: the box section ran (rooms stop here) */
        const CARVE_DONE = 1;
        /** carveStep outcome: reach-pruned - the whole worm dies */
        const CARVE_PRUNED = 2;

        /** @var int the LargeFeature +4 member (region half-size / length source) */
        private $range = self::RANGE;

        /** @var int|null the level seed (vanilla reads it from BiomeSource+0x30 inside apply) */
        private $worldSeed;

        /** @var float[]|null Math::mSin - the 65536-entry float32 table (lazy) */
        private static $sinTable = null;

        /** @var float[]|null the float32 image of the vanilla literals (lazy) */
        private static $f32c = null;

        /**
         * @param int|null $worldSeed the LEVEL seed used by applyToChunk's
         *                             region grid; when null, the seed of
         *                             the passed Random at call time is
         *                             used (seed the stream with the raw
         *                             level seed before calling).
         */
        public function __construct($worldSeed = null){
                $this->worldSeed = $worldSeed;
        }

        /**
         * The float32 image of a vanilla literal - the game multiplies
         * in single precision, so e.g. 0.1f (0.100000001490116...) and
         * not the double 0.1 must hit every product.
         *
         * @param string $key
         *
         * @return float
         */
        private static function f32c($key){
                if(self::$f32c === null){
                        self::$f32c = [
                                'pi' => F32::f32(3.1415927),
                                '2pi' => F32::f32(6.2831855),
                                'hpi' => F32::f32(1.5707964),
                                'third' => F32::f32(0.33333334),
                                'sin_scale' => F32::f32(10430.378),
                                'p01' => F32::f32(0.1),
                                'p075' => F32::f32(0.75),
                                'p09' => F32::f32(0.9),
                                'p07' => F32::f32(0.7),
                                'p092' => F32::f32(0.92),
                                'm07' => F32::f32(-0.7),
                        ];
                }
                return self::$f32c[$key];
        }

        /*
         * Math::mSin - MCPE's float32 sine table:
         *   mSin[i] = (float) sin(i * 2pi / 65536)
         * consumed as (the LargeHellCaveFeature twin, addr 0x00606548+,
         * shows both inlined):
         *   Math::sin(f) = mSin[(int)(f * 10430.378f)          & 0xFFFF]
         *   Math::cos(f) = mSin[(int)(f * 10430.378f + 16384.0f) & 0xFFFF]
         */

        /**
         * @return float[]
         */
        private static function sinTable(){
                if(self::$sinTable === null){
                        $table = [];
                        for($i = 0; $i < 65536; ++$i){
                                $table[$i] = F32::f32(sin($i * M_PI * 2.0 / 65536.0));
                        }
                        self::$sinTable = $table;
                }
                return self::$sinTable;
        }

        /**
         * ARM VCVT.S32.F32 semantics: truncation toward zero with
         * saturation at INT32 range ((int) alone in PHP would keep the
         * full 64-bit low bits of a huge float instead of saturating).
         *
         * @param float $f
         *
         * @return int
         */
        private static function vcvtS32($f){
                if($f >= 2147483648.0){
                        return 0x7FFFFFFF;
                }
                if($f < -2147483648.0){
                        return -0x80000000;
                }
                return (int) $f;
        }

        /**
         * Math::sin(float) - the table lookup, float32 index math.
         *
         * @param float $f
         *
         * @return float
         */
        protected static function mSin($f){
                $table = self::sinTable();
                $idx = self::vcvtS32(F32::f32($f * self::f32c('sin_scale'))) & 0xFFFF;
                return $table[$idx];
        }

        /**
         * Math::cos(float) - mSin shifted by a quarter rotation.
         *
         * @param float $f
         *
         * @return float
         */
        protected static function mCos($f){
                $table = self::sinTable();
                $idx = self::vcvtS32(F32::f32(F32::f32($f * self::f32c('sin_scale')) + 16384.0)) & 0xFFFF;
                return $table[$idx];
        }

        /**
         * LargeFeature::apply (addr 0x005ebe6c) + the LargeCaveFeature
         * virtual at vtable+0xc - the per-chunk cave entry.
         *
         * Scans the 17x17 region-cell grid around (chunkX, chunkZ),
         * re-seeding the SHARED passed Random per cell with
         * worldSeed ^ (x*A + z*B) (A/B = the first two MT19937(worldSeed)
         * draws, each (draw >> 2) * 2 + 1), and runs addFeature for
         * every cell - so caves started in neighbouring chunks within
         * +-8 carve into this chunk.  The stream is left in the last
         * cell's state (vanilla postProcess re-seeds it afterwards too).
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $chunkX the chunk being postprocessed
         * @param int            $chunkZ
         */
        public function applyToChunk(ChunkManager $level, MTRandomCompat $random, $chunkX, $chunkZ){
                $seed = $this->worldSeed !== null ? $this->worldSeed : $random->getSeed();
                $seed &= 0xFFFFFFFF;

                /* the scramble multipliers, drawn from the shared stream
                 * after setSeed(worldSeed) - exactly apply()'s use of
                 * its Random& parameter */
                $random->setSeed($seed);
                $a = (($random->genrandInt32() >> 2) * 2 + 1) & 0xFFFFFFFF;
                $b = (($random->genrandInt32() >> 2) * 2 + 1) & 0xFFFFFFFF;

                $n = $this->range;
                for($x = $chunkX - $n; $x <= $chunkX + $n; ++$x){
                        $xHash = ($x * $a) & 0xFFFFFFFF;
                        for($z = $chunkZ - $n; $z <= $chunkZ + $n; ++$z){
                                $cellSeed = ($seed ^ (($z * $b + $xHash) & 0xFFFFFFFF)) & 0xFFFFFFFF;
                                $random->setSeed($cellSeed);
                                $this->addFeature($level, $random, $x, $z, $chunkX, $chunkZ);
                        }
                }
        }

        /**
         * LargeCaveFeature::addFeature(LevelChunk&, BiomeSource*, Random&,
         * int cellX, int cellZ) - addr 0x006228c8.
         *
         * One region cell of the cave system: a 1-in-15 gate, then a
         * bounded number of cave attempts, each picking a start inside
         * the CELL chunk and spawning a room (1 in 4) plus 1-4 tunnels
         * from the same point.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $chunkX the region cell the caves START in
         * @param int            $chunkZ
         * @param int|null       $targetChunkX the chunk being carved
         *                                       (defaults to the cell)
         * @param int|null       $targetChunkZ
         */
        public function addFeature(ChunkManager $level, MTRandomCompat $random,
                        $chunkX, $chunkZ, $targetChunkX = null, $targetChunkZ = null){
                if($targetChunkX === null or $targetChunkZ === null){
                        $targetChunkX = $chunkX;
                        $targetChunkZ = $chunkZ;
                }

                /* the 4-draw gate: draw order r1, r2, r3, r4 */
                $r1 = $random->genrandInt32();
                $r2 = $random->genrandInt32();
                $r3 = $random->genrandInt32();
                $r4 = $random->genrandInt32();

                if($r4 % 15 !== 0){
                        return;
                }

                /* the nested nextInt idiom:
                 * count = nextInt(nextInt(nextInt(40) + 1) + 1) */
                $count = $r3 % (($r2 % (($r1 % 40) + 1)) + 1);
                if($count === 0){
                        return;
                }

                for($i = 0; $i < $count; ++$i){
                        /* the attempt's start position:
                         * 4 draws - x, y-bound, y, z (in that order) */
                        $xDraw = $random->genrandInt32();
                        $ybDraw = $random->genrandInt32();
                        $yDraw = $random->genrandInt32();
                        $zDraw = $random->genrandInt32();

                        $sx = F32::i2f(($xDraw & 0xf) + $chunkX * 16);
                        $sy = F32::i2f($yDraw % ($ybDraw % 120 + 8));
                        $sz = F32::i2f(($zDraw & 0xf) + $chunkZ * 16);

                        /* the room roll doubles as the tunnel-count roll */
                        $roomRoll = $random->genrandInt32();
                        if(($roomRoll & 3) === 0){
                                $this->addRoom($level, $random, $sx, $sy, $sz, $targetChunkX, $targetChunkZ);
                                $tunnelCount = ($random->genrandInt32() & 3) + 1;
                        }else{
                                $tunnelCount = 1;
                        }

                        for($t = 0; $t < $tunnelCount; ++$t){
                                /* the tunnel header: yaw, pitch, then the
                                 * two radius draws (nextFloat()*2 + nextFloat()) */
                                $yaw = F32::f32(self::rand01($random) * self::f32c('2pi'));
                                $pitch = F32::f32(F32::f32(self::rand01($random) - 0.5) * 0.25);

                                $rA = self::rand01($random);
                                $rB = self::rand01($random);
                                $radius = F32::f32(F32::f32($rA + $rA) + $rB);

                                $this->addTunnel($level, $random, $sx, $sy, $sz,
                                                $radius, $yaw, $pitch, 0, 0, 1.0,
                                                $targetChunkX, $targetChunkZ);
                        }
                }
        }

        /**
         * The Feature virtual place(BlockSource&, BlockPos const&, Random&).
         *
         * RECONSTRUCTED - LargeCaveFeature never overrides it in the
         * decompile (the cave is driven via apply/addFeature); this
         * satisfies the Feature contract by carving one worm out of
         * (x, y, z) with addFeature's 4-draw tunnel header.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         *
         * @return bool
         */
        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                $yaw = F32::f32(self::rand01($random) * self::f32c('2pi'));
                $pitch = F32::f32(F32::f32(self::rand01($random) - 0.5) * 0.25);

                $rA = self::rand01($random);
                $rB = self::rand01($random);
                $radius = F32::f32(F32::f32($rA + $rA) + $rB);

                $this->addTunnel($level, $random, F32::i2f($x), F32::i2f($y), F32::i2f($z),
                                $radius, $yaw, $pitch, 0, 0, 1.0, $x >> 4, $z >> 4);
                return true;
        }

        /**
         * LargeCaveFeature::addRoom(Random&, LevelChunk&, Vec3 const&) -
         * addr 0x00622728: ONE genrand draw from the passed stream, the
         * raw value converted straight to float (VCVT.F32.U32), then the
         * addTunnel call whose stack args Ghidra lost.  The draw feeds
         * the room's yaw (see the header note); the other args are the
         * reconstruction: a 7.5-radius sphere (step -1 = room mode,
         * length 0 = the default 112, so the single carve happens at
         * the middle step with sin(pi/2) = 1).
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param float          $x
         * @param float          $y
         * @param float          $z
         * @param int            $chunkX the chunk being carved
         * @param int            $chunkZ
         */
        public function addRoom(ChunkManager $level, MTRandomCompat $random, $x, $y, $z, $chunkX, $chunkZ){
                $angle = F32::i2f($random->genrandInt32() & 0xFFFFFFFF);
                $this->addTunnel($level, $random, $x, $y, $z,
                                self::ROOM_RADIUS_SCALE, $angle, 0.0, -1, 0, 1.0, $chunkX, $chunkZ);
        }

        /**
         * LargeCaveFeature::addTunnel(Random&, LevelChunk&, Vec3 const&,
         * float radiusScale, float yaw, float pitch, int step, int length,
         * float yScale) - addr 0x00621bd8 - the cave worm.
         *
         * Consumes exactly ONE draw from the PASSED Random (the seed of
         * the worm's own LOCAL MT19937, draw >> 1); every further draw is
         * from that local stream, including the recursive fork children
         * (they get the parent's local passed in and each draw their own
         * seed from it).
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param float          $x           the Vec3 start (float32 values)
         * @param float          $y
         * @param float          $z
         * @param float          $radiusScale the radius profile scale
         * @param float          $yaw         horizontal heading
         * @param float          $pitch       vertical drift angle
         * @param int            $step        -1 = room mode (carve once at
         *                                     the middle step, no forks,
         *                                     no carve roll)
         * @param int            $length      total worm length; < 1 = the
         *                                     (range-1)*16 default minus a
         *                                     random cut
         * @param float          $yScale      the vertical squash of the
         *                                     carve ellipse (1.0 here,
         *                                     0.5 in the Nether twin)
         * @param int            $chunkX      the chunk being carved (the
         *                                     clamps of the carve box)
         * @param int            $chunkZ
         */
        private function addTunnel(ChunkManager $level, MTRandomCompat $random,
                        $x, $y, $z, $radiusScale, $yaw, $pitch, $step, $length, $yScale, $chunkX, $chunkZ){
                /* LevelChunk::getPosition -> the target chunk's centre */
                $centerX = F32::i2f($chunkX * 16 + 8);
                $centerZ = F32::i2f($chunkZ * 16 + 8);

                /* the Vec3 copy the worm walks */
                $tx = $x;
                $ty = $y;
                $tz = $z;

                /* ONE draw from the PASSED random -> the local worm seed */
                $local = new MTRandomCompat($random->genrandInt32() >> 1);

                /* the default length: (range - 1) * 16, minus a random cut */
                if($length < 1){
                        $length = ($this->range - 1) * 16;
                        $bound = $length >> 2;
                        if($bound !== 0){
                                $length -= $local->genrandInt32() % $bound;
                        }
                }

                $isRoom = ($step === -1);
                if($isRoom){
                        $step = intdiv($length, 2);
                }

                /* the fork step roll (dead for rooms - drawn anyway) */
                $forkStep = 0;
                if(intdiv($length, 2) !== 0){
                        $forkStep = $local->genrandInt32() % intdiv($length, 2);
                }

                /* the shrink modifier: one roll for the WHOLE worm -
                 * 1-in-6 worms decay their pitch slowly (0.92) */
                $modRoll = $local->genrandInt32();
                $mod = self::f32c($modRoll % 6 === 0 ? 'p092' : 'p07');

                if($step >= $length){
                        return;
                }

                $stepsLeft = $length - $step;
                $lenF = F32::i2f($length);
                $pitchDrift = 0.0;
                $yawDrift = 0.0;

                do{
                        /* the radius profile: sin(pi * step / length) */
                        $stepF = F32::i2f($step);
                        $profile = F32::f32(F32::f32(self::f32c('pi') / $lenF) * $stepF);
                        $sinProfile = self::mSin($profile);

                        /* the position advance with the CURRENT angles:
                         *   x += cos(pitch) * cos(yaw)
                         *   y += sin(pitch)
                         *   z += cos(pitch) * sin(yaw)
                         * (the hell twin shows the raw mSin table) */
                        $sPitch = self::mSin($pitch);
                        $cPitch = self::mCos($pitch);
                        $cYaw = self::mCos($yaw);
                        $sYaw = self::mSin($yaw);

                        $ty = F32::f32($ty + $sPitch);
                        $tx = F32::f32($tx + F32::f32($cPitch * $cYaw));
                        $tz = F32::f32($tz + F32::f32($cPitch * $sYaw));

                        /* the angle updates (they apply from the NEXT
                         * step on):  yaw += yawDrift * 0.1 */
                        $yaw = F32::f32($yaw + F32::f32($yawDrift * self::f32c('p01')));
                        $dA = self::rand01($local);
                        /* pitch = pitch * mod + pitchDrift * 0.1 */
                        $pitch = F32::f32(F32::f32($pitch * $mod) + F32::f32($pitchDrift * self::f32c('p01')));
                        $dB = self::rand01($local);
                        $dC = self::rand01($local);
                        $pitchDrift = F32::f32(F32::f32($pitchDrift * self::f32c('p09'))
                                        + F32::f32(F32::f32($dC + $dC) * F32::f32($dA - $dB)));
                        $dG = self::rand01($local);
                        $dH = self::rand01($local);
                        $dI = self::rand01($local);
                        $yawDrift = F32::f32(F32::f32($yawDrift * self::f32c('p075'))
                                        + F32::f32(F32::f32($dI * 4.0) * F32::f32($dG - $dH)));

                        /* the fork / carve roll */
                        $carve = false;
                        if($step === $forkStep + ($length >> 2) and !$isRoom){
                                if($radiusScale > 1.0){
                                        /* the definite split: two children
                                         * with yaw -/+ pi/2 and pitch / 3,
                                         * re-walking the remaining steps;
                                         * the parent returns */
                                        $r1 = self::rand01($local);
                                        $childPitch = F32::f32($pitch * self::f32c('third'));
                                        $this->addTunnel($level, $local, $tx, $ty, $tz,
                                                        F32::f32(F32::f32($r1 * 0.5) + 0.5),
                                                        F32::f32($yaw - self::f32c('hpi')), $childPitch,
                                                        $step, $length, 1.0, $chunkX, $chunkZ);
                                        $r2 = self::rand01($local);
                                        $this->addTunnel($level, $local, $tx, $ty, $tz,
                                                        F32::f32(F32::f32($r2 * 0.5) + 0.5),
                                                        F32::f32($yaw + self::f32c('hpi')), $childPitch,
                                                        $step, $length, 1.0, $chunkX, $chunkZ);
                                        return;
                                }
                                $roll = $local->genrandInt32();
                                $carve = ($roll & 3) !== 0;
                        }elseif(!$isRoom){
                                $roll = $local->genrandInt32();
                                $carve = ($roll & 3) !== 0;
                        }else{
                                $carve = true; /* rooms carve every reached step */
                        }

                        if($carve){
                                $result = $this->carveStep($level, $sinProfile, $tx, $ty, $tz,
                                                $radiusScale, $yScale, $stepsLeft,
                                                $centerX, $centerZ, $chunkX, $chunkZ);
                                if($result === self::CARVE_PRUNED){
                                        /* the worm can never reach this chunk */
                                        return;
                                }
                                if($isRoom and $result === self::CARVE_DONE){
                                        /* the room is done after one box;
                                         * a water hit (CARVE_WALK) keeps it walking */
                                        return;
                                }
                        }

                        --$stepsLeft;
                        ++$step;
                }while($stepsLeft !== 0);
        }

        /**
         * The carve of ONE worm step (the 0x00631f40 block of addTunnel,
         * addr 0x00621bd8): the reach prune, the chunk bounds, the water
         * guard and the elliptical dig.  Drawless.
         *
         * @param ChunkManager $level
         * @param float        $sinProfile sin(pi * step / length)
         * @param float        $tx         the worm head
         * @param float        $ty
         * @param float        $tz
         * @param float        $radiusScale
         * @param float        $yScale
         * @param int          $stepsLeft  steps still ahead of the head
         * @param float        $centerX    the target chunk centre (x)
         * @param float        $centerZ
         * @param int          $chunkX     the target chunk
         * @param int          $chunkZ
         *
         * @return int self::CARVE_* (PRUNED kills the worm, DONE lets a
         *                           room stop, WALK keeps stepping)
         */
        private function carveStep(ChunkManager $level, $sinProfile,
                        $tx, $ty, $tz, $radiusScale, $yScale, $stepsLeft,
                        $centerX, $centerZ, $chunkX, $chunkZ){
                /* the reach prune:
                 * (radiusScale + 18)^2 < dx^2 + dz^2 - stepsLeft^2 */
                $stepsF = F32::i2f($stepsLeft);
                $reach = F32::f32(F32::f32($radiusScale + 18.0) * F32::f32($radiusScale + 18.0));
                $dx = F32::f32($tx - $centerX);
                $dz = F32::f32($tz - $centerZ);
                $distSq = F32::f32(F32::f32(F32::f32($dx * $dx) + F32::f32($dz * $dz))
                                - F32::f32($stepsF * $stepsF));
                if($reach < $distSq){
                        return self::CARVE_PRUNED;
                }

                $radius = F32::f32(F32::f32($sinProfile * $radiusScale) + 1.5);
                $twoR = F32::f32($radius + $radius);

                /* the chunk-bounds acceptance: the head (padded by the
                 * diameter) must overlap [center - 16, center + 16] */
                if(F32::f32(F32::f32($centerX - $twoR) - 16.0) <= $tx
                                and F32::f32(F32::f32($centerZ - $twoR) - 16.0) <= $tz){
                        $xMax = F32::f32(F32::f32($centerX + 16.0) + $twoR);
                        if($tx <= $xMax){
                                $zMax = F32::f32(F32::f32($centerZ + 16.0) + $twoR);
                                if($tz <= $zMax){
                                        /* the carve box, chunk-local, from floor()s
                                         * (the horizontal extent uses the plain
                                         * radius, the vertical uses radius * yScale) */
                                        $minX = (self::vcvtS32((int) floor((float) F32::f32($tx - $radius)))
                                                        - $chunkX * 16) - 1;
                                        if($minX < 0){
                                                $minX = 0;
                                        }
                                        $ry = F32::f32($radius * $yScale);
                                        $maxX = ($chunkX * -16) + self::vcvtS32((int) floor((float) F32::f32($radius + $tx))) + 1;
                                        if($maxX > 16){
                                                $maxX = 16;
                                        }
                                        $minY = self::vcvtS32((int) floor((float) F32::f32($ty - $ry))) - 1;
                                        if($minY < 1){
                                                $minY = 1;
                                        }
                                        $yTop = self::vcvtS32((int) floor((float) F32::f32($ry + $ty))) + 1;
                                        if($yTop > 120){
                                                $yTop = 120;
                                        }
                                        $minZ = (self::vcvtS32((int) floor((float) F32::f32($tz - $radius)))
                                                        - $chunkZ * 16) - 1;
                                        if($minZ < 0){
                                                $minZ = 0;
                                        }
                                        $maxZ = ($chunkZ * -16) + self::vcvtS32((int) floor((float) F32::f32($radius + $tz))) + 1;
                                        if($maxZ > 16){
                                                $maxZ = 16;
                                        }

                                        if($minX < $maxX and $minZ < $maxZ){
                                                /* pass 1: the water guard - ANY flowing or
                                                 * still water in a box column aborts the
                                                 * whole step's dig (the worm keeps walking) */
                                                $hitWater = false;
                                                for($lx = $minX; $lx < $maxX and !$hitWater; ++$lx){
                                                        $wx = $chunkX * 16 + $lx;
                                                        for($lz = $minZ; $lz < $maxZ; ++$lz){
                                                                $wz = $chunkZ * 16 + $lz;
                                                                for($yy = $yTop + 1; $yy >= $minY - 1; --$yy){
                                                                        $id = self::getBlock($level, $wx, $yy, $wz);
                                                                        if($id === Block::WATER or $id === Block::STILL_WATER){
                                                                                $hitWater = true;
                                                                                break;
                                                                        }
                                                                }
                                                                if($hitWater){
                                                                        break;
                                                                }
                                                        }
                                                }

                                                /* pass 2: the elliptical dig */
                                                if(!$hitWater){
                                                        $invR = F32::f32(1.0 / $radius);
                                                        $invRY = F32::f32(1.0 / $ry);
                                                        for($lx = $minX; $lx < $maxX; ++$lx){
                                                                $wx = $chunkX * 16 + $lx;
                                                                $worldX = F32::i2f($lx + $chunkX * 16);
                                                                $xDist = F32::f32(F32::f32(F32::f32(0.5 - $tx) + $worldX) * $invR);
                                                                for($lz = $minZ; $lz < $maxZ; ++$lz){
                                                                        $wz = $chunkZ * 16 + $lz;
                                                                        $worldZ = F32::i2f($lz + $chunkZ * 16);
                                                                        $zDist = F32::f32(F32::f32(F32::f32(0.5 - $tz) + $worldZ) * $invR);
                                                                        $xz2 = F32::f32(F32::f32($xDist * $xDist) + F32::f32($zDist * $zDist));

                                                                        /* column outside the ellipse, or an
                                                                         * empty y span -> skip the column */
                                                                        if($xz2 >= 1.0 or $yTop - 1 < $minY){
                                                                                continue;
                                                                        }

                                                                        $grassFlag = false;
                                                                        /* the vanilla y loop tests the
                                                                         * ellipse at y but writes the
                                                                         * pointer at y + 1 (see the class
                                                                         * header) - carve target C: */
                                                                        for($testY = $yTop - 1; $testY >= $minY; --$testY){
                                                                                $worldY = F32::i2f($testY);
                                                                                $yDist = F32::f32(F32::f32(F32::f32(0.5 - $ty) + $worldY) * $invRY);

                                                                                /* the walkable floor: skip
                                                                                 * cells >= 0.7 below the
                                                                                 * tunnel centre */
                                                                                if($yDist <= self::f32c('m07')){
                                                                                        continue;
                                                                                }
                                                                                if(F32::f32($xz2 + F32::f32($yDist * $yDist)) >= 1.0){
                                                                                        continue;
                                                                                }

                                                                                $c = $testY + 1;
                                                                                $idC = $level->getBlockIdAt($wx, $c, $wz);

                                                                                if($idC === Block::GRASS){
                                                                                        $grassFlag = true;
                                                                                }
                                                                                if(!self::isDiggable($idC, $level->getBlockIdAt($wx, $c + 1, $wz))){
                                                                                        continue;
                                                                                }

                                                                                if($testY > 9){
                                                                                        if($this->_thinSand($level, $wx, $c, $wz, $testY)){
                                                                                                /* the lowest sand above
                                                                                                 * the hole: sandstone
                                                                                                 * (red if the carved
                                                                                                 * sand was red) */
                                                                                                $cap = Block::SANDSTONE;
                                                                                                if($level->getBlockDataAt($wx, $testY + 1, $wz) === 1){
                                                                                                        $cap = Block::RED_SANDSTONE;
                                                                                                }
                                                                                                $level->setBlockIdAt($wx, $c + 1, $wz, $cap);
                                                                                        }
                                                                                        $level->setBlockIdAt($wx, $c, $wz, Block::AIR);
                                                                                        if($grassFlag and $level->getBlockIdAt($wx, $c - 1, $wz) === Block::DIRT){
                                                                                                /* dirt under a carved-through
                                                                                                 * grass column turns to grass */
                                                                                                $level->setBlockIdAt($wx, $c - 1, $wz, Block::GRASS);
                                                                                        }
                                                                                }else{
                                                                                        /* deep worms flood their
                                                                                         * floor with flowing lava */
                                                                                        $level->setBlockIdAt($wx, $c, $wz, Block::LAVA);
                                                                                        /* vanilla also defers a
                                                                                         * light emitter at (x, testY, z)
                                                                                         * via LevelChunk::deferLightEmitter
                                                                                         * - not ported (see header) */
                                                                                }
                                                                        }
                                                                }
                                                        }
                                                }
                                        }

                                        /* the box section completed - a room
                                         * stops here (vanilla: if (isRoom)
                                         * return, reached whether or not the
                                         * box was non-empty / dug) */
                                        return self::CARVE_DONE;
                                }
                        }
                }

                /* out-of-chunk or water-aborted: keep walking */
                return self::CARVE_WALK;
        }

        /**
         * LargeCaveFeature::isDiggable(int id, int aboveBlock) -
         * addr 0x00605700: what the cave may dig through.  Sand is only
         * diggable when the block ABOVE it is not still water (the
         * water would pour into the worm);  gravel, ores and everything
         * else stay untouched.
         *
         * @param int $id
         * @param int $above the block above the candidate (the SAND rule)
         *
         * @return bool
         */
        public static function isDiggable($id, $above){
                if($id === Block::STONE or $id === Block::DIRT or $id === Block::GRASS
                                or $id === Block::HARDENED_CLAY or $id === Block::STAINED_CLAY
                                or $id === Block::SANDSTONE or $id === Block::RED_SANDSTONE
                                or $id === Block::MYCELIUM or $id === Block::PODZOL){
                        return true;
                }
                if($id === Block::SAND){
                        return $above !== Block::WATER and $above !== Block::STILL_WATER;
                }
                return false;
        }

        /**
         * LargeCaveFeature::_thinSand(uint8_t* block, int y) -
         * addr 0x006056d4: true when the carve target sits under a
         * thick sand ceiling - the block above, and two more above it,
         * are all sand - so the pile must be thinned (the caller turns
         * the lowest sand into sandstone to stop a cave-in).
         *
         * @param ChunkManager $level
         * @param int          $wx     the carve target's world x
         * @param int          $wy     the carve target's world y
         * @param int          $wz
         * @param int          $testY  the ellipse-tested y (the vanilla
         *                             guard: testY < 125)
         *
         * @return bool
         */
        private function _thinSand(ChunkManager $level, $wx, $wy, $wz, $testY){
                if($testY >= 125){
                        return false;
                }
                if(self::getBlock($level, $wx, $wy + 1, $wz) !== Block::SAND){
                        return false;
                }
                $b2 = self::getBlock($level, $wx, $wy + 2, $wz);
                if($b2 !== Block::SAND){
                        return false;
                }
                return self::getBlock($level, $wx, $wy + 3, $wz) === $b2;
        }
}
