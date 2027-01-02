<?php

/*
 * MCPE 0.14.3 biome layer - ZoomLayer
 * Reconstructed from libminecraftpe.so:
 *   ZoomLayer::fillArea     - addr 0x0060ffb0
 *   ZoomLayer::zoom(seed, layer, count) - addr 0x00611258
 *
 * The zoom doubles the resolution of the parent layer. The center of each
 * 2x2 output square is chosen with selectModeOrRandom (Layer::_modeOrRandom);
 * FuzzyZoomLayer (separate file) overrides that with a plain random pick.
 *
 */

namespace pocketmine\level\generator\biome\layer;

class ZoomLayer extends Layer{

        /**
         * ZoomLayer::zoom(unsigned int, shared_ptr<Layer>&, int) - addr 0x00611258
         * (magnify in the desktop edition).
         *
         * NOTE: the loop body constructs every zoom layer with the CONSTANT
         * seed + 1 (the ARM code passes `param_2 + 1` on every iteration and
         * never touches param_2 again) - NOT seed + i like the desktop
         * helper. This is one of the small PE-vs-Java differences and it
         * changes the whole chunk-seed stream, so keep it exactly as is.
         *
         * @param int   $seed
         * @param Layer $parent
         * @param int   $count
         *
         * @return Layer
         */
        public static function zoom($seed, Layer $parent, $count){
                for($i = 0; $i < $count; ++$i){
                        $parent = new ZoomLayer($seed + 1, $parent);
                }

                return $parent;
        }

        /**
         * @param int   $seed
         * @param Layer $parent
         */
        public function __construct($seed, Layer $parent){
                parent::__construct($seed);
                $this->setParent($parent);
        }

        /**
         * ZoomLayer::fillArea - addr 0x0060ffb0
         *
         * @param LayerData $data
         * @param int $x
         * @param int $z
         * @param int $width
         * @param int $height
         */
        protected function fillArea(LayerData $data, $x, $z, $width, $height){
                $parentX = $x >> 1;
                $parentZ = $z >> 1;
                $parentW = ($width >> 1) + 2;
                $parentH = ($height >> 1) + 2;

                $this->getParent()->fillArea($data, $parentX, $parentZ, $parentW, $parentH);

                $src =& $data->front();
                $dst =& $data->back();

                // working grid: stride = ((width >> 1) + 1) * 2 columns
                $stride = (($width >> 1) + 1) * 2;
                $rows = ($height >> 1) + 1; // parent rows visited

                for($row = 0; $row < $rows; ++$row){
                        $srcRow = $row * $parentW;
                        for($col = 0, $cols = ($width >> 1) + 1; $col < $cols; ++$col){
                                /*
                                 * corners of this parent cell:
                                 *   NW = src[col + row*parentW]
                                 *   SW = src[col + (row+1)*parentW]
                                 *   NE = src[col+1 + row*parentW]
                                 *   SE = src[col+1 + (row+1)*parentW]
                                 */
                                $nw = $src[$col + $srcRow];
                                $sw = $src[$col + $srcRow + $parentW];
                                $ne = $src[$col + 1 + $srcRow];
                                $se = $src[$col + 1 + $srcRow + $parentW];

                                // initRandom((parentX + col) << 1, (parentZ + row) << 1)
                                $this->initRandom(($parentX + $col) << 1, ($parentZ + $row) << 1);

                                $base = ($col * 2) + ($row * 2) * $stride;

                                $dst[$base] = $nw;
                                $dst[$base + $stride] = $this->pickRandom([$nw, $sw]);              // bottom-left
                                $dst[$base + 1] = $this->pickRandom([$nw, $ne]);                    // top-right
                                $dst[$base + $stride + 1] = $this->selectCenter($nw, $ne, $sw, $se); // center
                        }
                }

                /*
                 * Copy the correct sub-rectangle out of the working grid, honouring
                 * the parity of x and z (odd coordinates shift the window).
                 */
                $offX = $x & 1;
                $offZ = $z & 1;

                for($row = 0; $row < $height; ++$row){
                        $srcRowStart = $offZ * $stride + $offX + $row * $stride;
                        $dstRowStart = $row * $width;
                        for($col = 0; $col < $width; ++$col){
                                $dst[$dstRowStart + $col] = $dst[$srcRowStart + $col];
                        }
                }

                $data->swap();
        }

        /**
         * Zoom uses selectModeOrRandom (Layer::_modeOrRandom) for the center.
         *
         * @param int $nw
         * @param int $ne
         * @param int $sw
         * @param int $se
         *
         * @return int
         */
        protected function selectCenter($nw, $ne, $sw, $se){
                return $this->modeOrRandom($nw, $ne, $sw, $se);
        }
}
