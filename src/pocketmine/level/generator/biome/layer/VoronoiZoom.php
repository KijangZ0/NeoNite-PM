<?php

/*
 * MCPE 0.14.3 biome layer - VoronoiZoom
 * Reconstructed from libminecraftpe.so: VoronoiZoom::fillArea - addr 0x0060ed48
 *
 * The final zoom from 1:4 biome cells to 1:1 block positions. For each
 * parent cell, four corner points are jittered within
 * ((r / 1024) - 0.5) * 3.6 of their corner (the desktop edition's famous
 * 3.6 spread), and each of the 16 output columns takes the nearest corner
 * (plain squared euclidean distance, no sqrt needed).
 *
 */

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\mcpe\F32;

class VoronoiZoom extends Layer{

        public function __construct($seed, Layer $parent){
                parent::__construct($seed);
                $this->setParent($parent);
        }

        protected function fillArea(LayerData $data, $x, $z, $width, $height){
                $px = ($x - 2) >> 2;
                $pz = ($z - 2) >> 2;
                $pw = ($width >> 2) + 2;
                $ph = ($height >> 2) + 2;

                $this->getParent()->fillArea($data, $px, $pz, $pw, $ph);

                $src =& $data->front();
                $dst =& $data->back();

                $stride = $pw * 4;
                /*
                 * Working buffer holds ((ph) * 4) rows of (pw * 4) columns:
                 * the sub-rows are written 4 per parent cell row.
                 */
                for($row = 0; $row < $ph - 1; ++$row){
                        for($col = 0; $col < $pw - 1; ++$col){
                                /* NW and SW are full-int loads in the binary; NE and SE
                                 * are zero-extended BYTE loads (VoronoiZoom.cpp:112-113)
                                 * - masked here for strict parity. */
                                $nw = $src[$col + $row * $pw];
                                $ne = $src[($col + 1) + $row * $pw] & 0xFF;
                                $sw = $src[$col + ($row + 1) * $pw];
                                $se = ($src[($col + 1) + ($row + 1) * $pw]) & 0xFF;

                                // four corner jitters, in the original order
                                $this->initRandom(($px + $col) << 2, ($pz + $row) << 2);
                                $nwX = $this->nextRandom(1024);
                                $nwZ = $this->nextRandom(1024);

                                $this->initRandom((($px + $col) + 1) << 2, ($pz + $row) << 2);
                                $neX = $this->nextRandom(1024);
                                $neZ = $this->nextRandom(1024);

                                $this->initRandom(($px + $col) << 2, (($pz + $row) + 1) << 2);
                                $swX = $this->nextRandom(1024);
                                $swZ = $this->nextRandom(1024);

                                $this->initRandom((($px + $col) + 1) << 2, (($pz + $row) + 1) << 2);
                                $seX = $this->nextRandom(1024);
                                $seZ = $this->nextRandom(1024);

                                /*
                                 * All jitter/distance arithmetic is float32 (NEON)
                                 * in the original - every step rounds through F32.
                                 * Corner layout in sub-cell units: NW (0,0), NE
                                 * (4,0), SW (0,4), SE (4,4); the +4 lives INSIDE the
                                 * subtracted offset exactly like the listing:
                                 *   dz = sy - ((r * 2^-10 - 0.5) * 3.6 [+ 4.0])
                                 */
                                $nwOX = F32::f32(F32::f32(F32::f32($nwX * 0.0009765625) - 0.5) * 3.6);
                                $nwOZ = F32::f32(F32::f32(F32::f32($nwZ * 0.0009765625) - 0.5) * 3.6);
                                $neOX = F32::f32(F32::f32(F32::f32(F32::f32($neX * 0.0009765625) - 0.5) * 3.6) + 4.0);
                                $neOZ = F32::f32(F32::f32(F32::f32($neZ * 0.0009765625) - 0.5) * 3.6);
                                $swOX = F32::f32(F32::f32(F32::f32($swX * 0.0009765625) - 0.5) * 3.6);
                                $swOZ = F32::f32(F32::f32(F32::f32(F32::f32($swZ * 0.0009765625) - 0.5) * 3.6) + 4.0);
                                $seOX = F32::f32(F32::f32(F32::f32(F32::f32($seX * 0.0009765625) - 0.5) * 3.6) + 4.0);
                                $seOZ = F32::f32(F32::f32(F32::f32(F32::f32($seZ * 0.0009765625) - 0.5) * 3.6) + 4.0);

                                for($sy = 0; $sy < 4; ++$sy){
                                        $baseOut = ($col * 4) + ($row * 4 + $sy) * $stride;
                                        for($sx = 0; $sx < 4; ++$sx){
                                                $dzNW = F32::f32(F32::i2f($sy) - $nwOZ);
                                                $dxNW = F32::f32(F32::i2f($sx) - $nwOX);
                                                $dNW = F32::f32(F32::f32($dzNW * $dzNW) + F32::f32($dxNW * $dxNW));

                                                $dzNE = F32::f32(F32::i2f($sy) - $neOZ);
                                                $dxNE = F32::f32(F32::i2f($sx) - $neOX);
                                                $dNE = F32::f32(F32::f32($dzNE * $dzNE) + F32::f32($dxNE * $dxNE));

                                                $dzSW = F32::f32(F32::i2f($sy) - $swOZ);
                                                $dxSW = F32::f32(F32::i2f($sx) - $swOX);
                                                $dSW = F32::f32(F32::f32($dzSW * $dzSW) + F32::f32($dxSW * $dxSW));

                                                $dzSE = F32::f32(F32::i2f($sy) - $seOZ);
                                                $dxSE = F32::f32(F32::i2f($sx) - $seOX);
                                                $dSE = F32::f32(F32::f32($dzSE * $dzSE) + F32::f32($dxSE * $dxSE));

                                                /*
                                                 * Exact tie-breaking of the original: a corner only
                                                 * wins when no other corner is <= it (north-west
                                                 * checked first, then north-east, then south-west).
                                                 */
                                                if(!($dSW <= $dNW or $dNE <= $dNW or $dSE <= $dNW)){
                                                        $v = $nw;
                                                }elseif(!($dSW <= $dNE or $dNW <= $dNE or $dSE <= $dNE)){
                                                        $v = $ne;
                                                }elseif(!($dNE <= $dSW or $dNW <= $dSW or $dSE <= $dSW)){
                                                        $v = $sw;
                                                }else{
                                                        $v = $se;
                                                }

                                                $dst[$baseOut + $sx] = $v;
                                        }
                                }
                        }
                }

                /*
                 * Copy out the requested window. The original offsets the working
                 * buffer by ((z - 2) & 3) rows and ((x - 2) & 3) columns.
                 */
                $offZ = ($z - 2) & 3;
                $offX = ($x - 2) & 3;

                for($row = 0; $row < $height; ++$row){
                        $srcRowStart = ($offZ + $row) * $stride + $offX;
                        $dstRowStart = $row * $width;
                        for($col = 0; $col < $width; ++$col){
                                $dst[$dstRowStart + $col] = $dst[$srcRowStart + $col];
                        }
                }

                $data->swap();
        }
}
