<?php

/*
 * RangedAttackGoal - PHP port of the MCPE 0.14.3 RangedAttackGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   RangedAttackGoal::canUse()             addr 0x004d072c
 *   RangedAttackGoal::canContinueToUse()   addr 0x004cf960
 *   RangedAttackGoal::tick()                addr 0x004fbe0c
 *   RangedAttackGoal::stop()                addr 0x004a4b7c
 *   RangedAttackGoal ctor (Mob&, float moveSpeed, int intervalMin,
 *     int intervalMax, float maxAttackDistance)  addr 0x004d5f10
 *     setRequiredControlFlags(MOVE|LOOK = 3)
 *
 * Registrations:
 *   Skeleton::_reassessWeaponGoal (addr 0x005126a0):
 *     RangedAttackGoal(mob, 1.0, 20, 60, 15.0) at priority 4
 *     (when carrying a bow; MeleeAttackGoal otherwise)
 *   Witch ctor: RangedAttackGoal(mob, 1.0, 60, 60, 10.0) at priority 2
 *
 * tick (matches Java 1.8 EntityAIArrowAttack):
 *   - seeTime++ while the target is visible, 0 otherwise
 *   - distSq <= maxAttackDistance^2 && seeTime >= 20 -> hold position
 *     (navigation->stop()), else move towards the target at moveSpeed
 *   - look at the target (30, 30)
 *   - --attackTime: when it hits 0 and the target is within range and
 *     visible: performRangedAttack(target, clamp(sqrt(distSq) /
 *     maxAttackDistance, 0.1, 1.0)) and attackTime =
 *     intervalMin + factor * (intervalMax - intervalMin); when it
 *     drops below 0 the cooldown is re-rolled the same way without
 *     shooting.
 *
 * Deviation: performRangedAttack lives on the mob (Skeleton::performRangedAttack
 * addr 0x00552f38 creates an Arrow with velocity 1.6) but Creature has no such
 * hook, so the shot is implemented by the overridable shootTarget() below
 * (default: spawn an Arrow entity aimed at the target, Java 1.8
 * EntityArrow(world, shooter, target, 1.6F, 14 - difficulty * 4) semantics).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\Player;

class RangedAttackGoal extends Goal{

	/** @var Creature */
	protected $mob;
	/** @var float */
	protected $moveSpeed;
	/** @var int */
	private $attackIntervalMin;
	/** @var int */
	private $attackIntervalMax;
	/** @var float */
	protected $maxAttackDistance;
	/** @var float */
	protected $maxAttackDistanceSq;
	/** @var Creature|Player|null */
	protected $target = null;
	/** @var int */
	private $attackTime = 0;
	/** @var int */
	protected $seeTicks = 0;

	/**
	 * @param Creature $mob
	 * @param float    $moveSpeed
	 * @param int      $attackIntervalMin
	 * @param int      $attackIntervalMax
	 * @param float    $maxAttackDistance
	 */
	public function __construct(Creature $mob, $moveSpeed, $attackIntervalMin, $attackIntervalMax, $maxAttackDistance){
		$this->mob = $mob;
		$this->moveSpeed = (float) $moveSpeed;
		$this->attackIntervalMin = (int) $attackIntervalMin;
		$this->attackIntervalMax = (int) $attackIntervalMax;
		$this->maxAttackDistance = (float) $maxAttackDistance;
		$this->maxAttackDistanceSq = $this->maxAttackDistance * $this->maxAttackDistance;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK);
	}

	public function canUse(){
		$target = $this->mob->getTarget();
		if($target === null or $target->closed or !$target->isAlive()){
			return false;
		}
		if($target instanceof Player){
			$this->mob->setPersistent();
		}
		$this->target = $target;
		return true;
	}

	public function canContinueToUse(){
		if($this->canUse()){
			return true;
		}
		return !$this->mob->getNavigation()->isDone();
	}

	public function stop(){
		$this->target = null;
		$this->mob->setAiming(false);
	}

	public function tick(){
		$target = $this->target;
		if($target === null or $target->closed or !$target->isAlive()){
			return;
		}

		$distSq = ($target->x - $this->mob->x) ** 2
			+ ($target->y - $this->mob->y) ** 2
			+ ($target->z - $this->mob->z) ** 2;

		$canSee = $this->mob->getSensing()->canSee($target);

		if($canSee){
			$this->seeTicks++;
		}else{
			$this->seeTicks = 0;
		}

		if($distSq <= $this->maxAttackDistanceSq and $this->seeTicks >= 20){
			// in range and seen for long enough - hold position
			$this->mob->getNavigation()->stop();
		}else{
			$this->mob->getNavigation()->moveTo($target->x, $target->y, $target->z, $this->moveSpeed);
		}

		$this->mob->getLookControl()->setLookAtEntity($target, 30.0, 30.0);

		/*
		 * Bow-draw pose: hold the arm up the whole time the target is
		 * in range and visible (vanilla skeletons keep aiming at their
		 * target between shots); the shot itself also fires an
		 * AnimatePacket swing from swing(). Clients that render the
		 * item-use pose from DATA_FLAG_ACTION show the drawn bow.
		 */
		$this->mob->setAiming($distSq <= $this->maxAttackDistanceSq and $canSee);

		$this->attackTime--;

		if($this->attackTime === 0){
			if($distSq > $this->maxAttackDistanceSq){
				return;
			}
			if(!$canSee){
				return;
			}

			$distFactor = sqrt($distSq) / $this->maxAttackDistance;
			$clamped = $distFactor;
			if($clamped < 0.1){
				$clamped = 0.1;
			}
			if($clamped > 1.0){
				$clamped = 1.0;
			}

			$this->shootTarget($target, $clamped);

			/*
			 * No swing here - vanilla Skeleton::performRangedAttack
			 * plays the "random.bow" sound and spawns the arrow without
			 * any arm animation (and the 0.14.3 client ignores
			 * AnimatePacket action 1 for non-players anyway). The aiming
			 * flag set above stays held for the clients that render the
			 * bow-draw pose from DATA_FLAG_ACTION.
			 */

			$this->attackTime = (int) floor($this->attackIntervalMin + $distFactor * ($this->attackIntervalMax - $this->attackIntervalMin));
		}elseif($this->attackTime < 0){
			// cooldown expired without a valid shot - re-roll it
			$this->attackTime = (int) floor($this->attackIntervalMin + (sqrt($distSq) / $this->maxAttackDistance) * ($this->attackIntervalMax - $this->attackIntervalMin));
		}
	}

	/**
	 * Skeleton::performRangedAttack (addr 0x00552f38) equivalent -
	 * spawns an Arrow aimed at the target.  Override for other
	 * projectiles (witch potions etc.).
	 *
	 * @param Creature|Player $target
	 * @param float           $distFactor clamped distance factor
	 */
	protected function shootTarget($target, $distFactor){
		$mob = $this->mob;

		// Java 1.8 EntityArrow(world, shooter, target, velocity, inaccuracy):
		// aim at the target's lower third, velocity 1.6, inaccuracy
		// 14 - difficulty * 4 (MCPE passes the difficulty into the
		// Arrow ctor, same mapping)
		$dx = $target->x - $mob->x;
		$dy = ($target->y + $target->height / 3.0) - ($mob->y + $mob->getEyeHeight());
		$dz = $target->z - $mob->z;
		$len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		if($len < 0.0001){
			return;
		}

		$inaccuracy = 14 - $mob->getLevel()->getServer()->getDifficulty() * 4;
		$rand = $mob->aiRandom;
		$gauss = function() use ($rand){
			if($rand !== null){
				// uniform approximation of nextGaussian()
				return ($rand->nextFloat() + $rand->nextFloat() + $rand->nextFloat() - 1.5) * 1.1547;
			}
			return (mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax() - 1.5) * 1.1547;
		};

		$velocity = 1.6; // 0x3fcccccd from Skeleton::performRangedAttack
		$motionX = ($dx / $len) * $velocity + $gauss() * 0.0075 * $inaccuracy;
		$motionY = ($dy / $len) * $velocity + $gauss() * 0.0075 * $inaccuracy;
		$motionZ = ($dz / $len) * $velocity + $gauss() * 0.0075 * $inaccuracy;

		$nbt = new CompoundTag("", [
			"Pos" => new ListTag("Pos", [
				new DoubleTag("", $mob->x),
				new DoubleTag("", $mob->y + $mob->getEyeHeight()),
				new DoubleTag("", $mob->z)
			]),
			"Motion" => new ListTag("Motion", [
				new DoubleTag("", $motionX),
				new DoubleTag("", $motionY),
				new DoubleTag("", $motionZ)
			]),
			"Rotation" => new ListTag("Rotation", [
				new FloatTag("", $mob->yaw),
				new FloatTag("", $mob->pitch)
			]),
		]);

		$arrow = Entity::createEntity("Arrow", $mob->chunk, $nbt, $mob);
		if($arrow !== null){
			$arrow->spawnToAll();
		}
	}

	public function appendDebugInfo(&$builder){
		$builder .= "ranged_attack";
	}
}
